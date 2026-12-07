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
                    <textarea id="department-message-text" class="form-control" rows="5" maxlength="4000" required></textarea>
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
        const mensagem = document.getElementById('department-message-text').value.trim();
        if (!selecionados.length || !instanceId || !mensagem) {
            status.textContent = 'Selecione os destinatários, a instância e escreva a mensagem.';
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
                    if (!resposta.ok || !dados.success) throw new Error(dados.message || 'Envio não confirmado.');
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
