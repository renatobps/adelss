@extends('layouts.porto')

@section('title', $pagina['titulo'])
@section('page-title', $pagina['titulo'])
@section('breadcrumbs')
    <li><a href="{{ $pagina['lista'] }}">{{ $pagina['modulo'] }}</a></li>
    <li><a href="{{ $pagina['voltar'] }}">{{ $pagina['nome'] }}</a></li>
    <li><span>Mensagem no WhatsApp</span></li>
@endsection

@section('content')
<section class="card">
    <header class="card-header"><h2 class="card-title">{{ $pagina['nome'] }}</h2></header>
    <div class="card-body">
        @if(array_key_exists('{rifa}', $pagina['variaveis']))
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                <span class="text-muted">Quer compartilhar os melhores vendedores no grupo?</span>
                <a href="{{ route('rifas.ranking-whatsapp.create', request()->route('rifa')) }}" class="btn btn-outline-success"><i class="fas fa-trophy me-1" aria-hidden="true"></i> Enviar Top 5 ao grupo</a>
            </div>
        @endif
        <form id="department-members-message" method="POST" action="{{ $pagina['enviar'] }}">
            @csrf
            <fieldset>
                <div class="mb-3">
                    <label class="form-label" for="department-send-instance">Instância do WhatsApp</label>
                    <select id="department-send-instance" class="form-select" required>
                        <option value="">Selecione uma instância conectada</option>
                        @foreach($instances as $instance)
                            <option value="{{ $instance['id'] }}">{{ $instance['name'] }}</option>
                        @endforeach
                    </select>
                    @if($instances->isEmpty())
                        <p class="text-muted mt-2">Nenhuma instância conectada disponível. Atualize a página após conectar uma.</p>
                    @endif
                </div>
                <div class="mb-3">
                    <label class="form-label" for="department-message-text">Mensagem</label>
                    <textarea id="department-message-text" class="form-control" rows="5" maxlength="4000" required placeholder="Olá, {nome}!" aria-describedby="member-message-variable-help member-message-length"></textarea>
                    <p id="member-message-length" class="small text-muted mt-1 mb-2" aria-live="polite">0 / 4.000 caracteres</p>
                    <div class="border rounded p-3">
                        <h3 class="h6">Variáveis disponíveis</h3>
                        <p id="member-message-variable-help" class="small text-muted mb-2">Clique em uma variável para inserir no texto. Ela será preenchida automaticamente para cada destinatário. A mensagem pronta deve ter até 4.000 caracteres.</p>
                        <div class="d-flex flex-wrap gap-2">
                            @foreach($pagina['variaveis'] as $variavel => $descricao)
                                <button type="button" class="btn btn-outline-secondary btn-sm text-start" style="min-height:44px" data-message-variable="{{ $variavel }}" aria-label="Inserir {{ $variavel }}: {{ $descricao }}" title="{{ $descricao }}"><code>{{ $variavel }}</code><span class="d-block small">{{ $descricao }}</span></button>
                            @endforeach
                        </div>
                        @if(array_key_exists('{cartelas}', $pagina['variaveis']))
                            <p class="small text-muted mt-2 mb-0">As variáveis de cartelas preenchem apenas o texto; esta tela não anexa arquivos.</p>
                        @endif
                        <p class="small text-danger mt-2 mb-0" data-variable-feedback role="status" hidden></p>
                    </div>
                </div>
                <div class="mb-2">
                    <h3 class="h5">Destinatários</h3>
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-select-all>Selecionar todos com WhatsApp</button>
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-clear-selection>Limpar seleção</button>
                </div>
                <div class="border rounded p-3 mb-3 overflow-auto" style="max-height: 20rem">
                    @forelse($members as $member)
                        <div class="form-check mb-1">
                            <input type="checkbox" class="form-check-input" id="department-send-{{ $member['id'] }}" value="{{ $member['id'] }}"
                                data-member="{{ $member['name'] }}" @disabled(!$member['hasPhone'])>
                            <label class="form-check-label" for="department-send-{{ $member['id'] }}">{{ $member['name'] }}@unless($member['hasPhone']) <small class="text-muted">· Sem WhatsApp válido</small>@endunless</label>
                        </div>
                    @empty
                        <p class="mb-0 text-muted">Nenhum destinatário cadastrado.</p>
                    @endforelse
                </div>
                <button type="submit" class="btn btn-success" @disabled($instances->isEmpty() || !$members->contains('hasPhone', true))>Enviar mensagem</button>
            </fieldset>
        </form>
        <p class="mt-3 mb-1" id="department-send-status" role="status" aria-live="polite"></p>
        <ul id="department-send-results"></ul>
    </div>
</section>
@endsection

@push('scripts')
<script>
(function () {
    const form = document.getElementById('department-members-message');
    const campos = form.querySelector('fieldset');
    const contatos = Array.from(form.querySelectorAll('[data-member]:not(:disabled)'));
    const status = document.getElementById('department-send-status');
    const resultados = document.getElementById('department-send-results');
    const mensagemInput = document.getElementById('department-message-text');
    const variableButtons = Array.from(form.querySelectorAll('[data-message-variable]'));
    const allowedVariables = new Set(variableButtons.map(button => button.dataset.messageVariable));
    const variableFeedback = form.querySelector('[data-variable-feedback]');
    const updateLength = () => {
        document.getElementById('member-message-length').textContent = mensagemInput.value.length.toLocaleString('pt-BR') + ' / 4.000 caracteres';
        variableFeedback.hidden = true;
    };
    mensagemInput.addEventListener('input', updateLength);
    variableButtons.forEach(button => button.addEventListener('click', () => {
        const variable = button.dataset.messageVariable;
        const start = mensagemInput.selectionStart;
        const end = mensagemInput.selectionEnd;
        if (mensagemInput.value.length - (end - start) + variable.length > mensagemInput.maxLength) {
            variableFeedback.textContent = 'Não há espaço para inserir esta variável. Reduza o texto da mensagem.';
            variableFeedback.hidden = false;
            return;
        }
        mensagemInput.setRangeText(variable, start, end, 'end');
        mensagemInput.focus();
        mensagemInput.dispatchEvent(new Event('input', { bubbles: true }));
    }));
    let enviando = false;
    window.addEventListener('beforeunload', function (event) {
        if (enviando) { event.preventDefault(); event.returnValue = ''; }
    });

    form.querySelector('[data-select-all]').addEventListener('click', () => contatos.forEach(contato => { contato.checked = true; }));
    form.querySelector('[data-clear-selection]').addEventListener('click', () => contatos.forEach(contato => { contato.checked = false; }));

    form.addEventListener('submit', async function (event) {
        event.preventDefault();
        if (enviando) return;

        const selecionados = contatos.filter(contato => contato.checked);
        const instanceId = document.getElementById('department-send-instance').value;
        const mensagem = mensagemInput.value.trim();
        if (!selecionados.length || !instanceId || !mensagem) {
            status.textContent = 'Selecione os destinatários, a instância e escreva a mensagem.';
            return;
        }
        const invalidVariables = [...new Set((mensagem.match(/\{[a-z_][a-z0-9_]*\}/gi) || []).filter(variable => !allowedVariables.has(variable)))];
        if (invalidVariables.length) {
            status.textContent = 'Variáveis não reconhecidas: ' + invalidVariables.join(', ') + '. Use as opções exibidas na tela.';
            mensagemInput.focus();
            return;
        }
        if (!window.confirm('Enviar a mensagem para ' + selecionados.length + ' destinatário(s)?')) return;

        enviando = true;
        campos.disabled = true;
        resultados.replaceChildren();
        let enviados = 0;

        try {
            for (const contato of selecionados) {
                status.textContent = 'Enviando para ' + contato.dataset.member + '…';
                const item = document.createElement('li');
                try {
                    const resposta = await fetch(form.action, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': form.querySelector('[name="_token"]').value,
                        },
                        body: JSON.stringify({member_id: contato.value, instance_id: instanceId, message: mensagem}),
                    });
                    const dados = await resposta.json();
                    if (!resposta.ok || !dados.success) throw new Error(dados.errors ? Object.values(dados.errors).flat().join(' ') : (dados.message || 'Envio não confirmado.'));
                    item.textContent = contato.dataset.member + ' · Enviado';
                    contato.checked = false;
                    enviados++;
                } catch (erro) {
                    item.textContent = contato.dataset.member + ' · ' + erro.message;
                }
                resultados.appendChild(item);
            }
            status.textContent = enviados + ' enviado(s) e ' + (selecionados.length - enviados) + ' não confirmado(s).';
        } finally {
            enviando = false;
            campos.disabled = false;
        }
    });
})();
</script>
@endpush
