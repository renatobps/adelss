@extends('layouts.porto')

@section('title', 'Enviar Top 5 ao grupo')
@section('page-title', 'Top 5 de vendas')
@section('breadcrumbs')
    <li><a href="{{ route('rifas.index') }}">Rifas</a></li>
    <li><a href="{{ route('rifas.show', $rifa) }}">{{ $rifa->nome }}</a></li>
    <li><span>Top 5 no WhatsApp</span></li>
@endsection

@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h2 class="h4 mb-1">Compartilhar os melhores vendedores</h2>
        <p class="text-muted mb-0">{{ $rifa->nome }} · Até cinco vendedores, por quantidade de números vendidos nesta rifa.</p>
    </div>
    <a href="{{ route('rifas.show', $rifa) }}" class="btn btn-default">Voltar à rifa</a>
</div>
<div class="row g-3">
    <div class="col-lg-6">
        <section class="card h-100">
            <header class="card-header"><h2 class="card-title"><i class="fas fa-trophy me-1" aria-hidden="true"></i> Prévia da mensagem</h2></header>
            <div class="card-body">
                @if($ranking->isEmpty())
                    <div class="alert alert-info mb-0">Ainda não há vendas com vendedor identificado para gerar o ranking.</div>
                @else
                    <div class="border rounded p-3 bg-light" style="white-space:pre-wrap;overflow-wrap:anywhere" id="ranking-preview">{{ $mensagem }}</div>
                    <p class="small text-muted mt-3 mb-0">Reservas e números disponíveis não entram no ranking. Empates são ordenados pelo nome do vendedor. O envio contém somente nomes e quantidades.</p>
                @endif
            </div>
        </section>
    </div>
    <div class="col-lg-6">
        <section class="card h-100">
            <header class="card-header"><h2 class="card-title"><i class="fab fa-whatsapp me-1" aria-hidden="true"></i> Enviar para o grupo</h2></header>
            <div class="card-body">
                <form id="rifa-ranking-send" action="{{ route('rifas.ranking-whatsapp.send', $rifa) }}" method="POST" data-groups-url="{{ route('rifas.ranking-whatsapp.groups', $rifa) }}" data-has-ranking="{{ $ranking->isNotEmpty() ? '1' : '0' }}">
                    @csrf
                    <input type="hidden" name="preview_hash" value="{{ hash('sha256', $mensagem) }}">
                    <fieldset>
                        <div class="mb-3">
                            <label for="ranking-instance" class="form-label">Instância do WhatsApp</label>
                            <select id="ranking-instance" name="instance_id" class="form-select" required>
                                <option value="">Selecione uma instância conectada</option>
                                @foreach($instances as $instance)
                                    <option value="{{ $instance['id'] }}">{{ $instance['name'] }}</option>
                                @endforeach
                            </select>
                            @if($instances->isEmpty())
                                <p class="small text-muted mt-2">Nenhuma instância conectada disponível. Conecte uma e atualize esta página.</p>
                            @endif
                        </div>
                        <div class="mb-3">
                            <label for="ranking-group-search" class="form-label">Buscar grupo</label>
                            <input id="ranking-group-search" class="form-control" type="search" placeholder="Ex.: Juventude+" autocomplete="off" disabled>
                        </div>
                        <div class="mb-3">
                            <label for="ranking-group" class="form-label">Grupo de destino</label>
                            <select id="ranking-group" name="group_jid" class="form-select" required disabled aria-describedby="ranking-group-help">
                                <option value="">Escolha a instância primeiro</option>
                            </select>
                            <p id="ranking-group-help" class="small text-muted mt-2">Serão listados os grupos da conta conectada. Juventude+ será selecionado quando houver um único grupo com esse nome. Confira o destino antes de enviar.</p>
                            <button type="button" class="btn btn-outline-secondary btn-sm" id="ranking-refresh-groups" disabled>Atualizar grupos</button>
                        </div>
                        <button class="btn btn-success" type="submit" id="ranking-submit" disabled><i class="fab fa-whatsapp me-1" aria-hidden="true"></i> Enviar Top 5 ao grupo</button>
                    </fieldset>
                </form>
                <div id="ranking-feedback" class="mt-3" role="status" aria-live="polite"></div>
                <a href="{{ route('rifas.ranking-whatsapp.create', $rifa) }}" class="d-inline-block mt-3">Atualizar prévia do ranking</a>
            </div>
        </section>
    </div>
</div>
@endsection

@push('scripts')
<script>
(function () {
    const form = document.getElementById('rifa-ranking-send');
    if (!form) return;
    const instance = document.getElementById('ranking-instance');
    const group = document.getElementById('ranking-group');
    const search = document.getElementById('ranking-group-search');
    const refresh = document.getElementById('ranking-refresh-groups');
    const submit = document.getElementById('ranking-submit');
    const feedback = document.getElementById('ranking-feedback');
    let groups = [], loading = false, sending = false, sent = false, requestId = 0;

    function state() {
        submit.disabled = loading || sending || sent || !instance.value || !group.value || form.dataset.hasRanking !== '1';
        refresh.disabled = loading || sending || sent || !instance.value;
    }
    function notify(message, success) {
        feedback.className = 'mt-3 alert ' + (success ? 'alert-success' : 'alert-info');
        feedback.textContent = message;
    }
    async function json(response) {
        let data;
        try { data = await response.json(); } catch (_) { throw new Error('Não foi possível ler a resposta. Atualize a página e confira sua sessão.'); }
        if (!response.ok) throw new Error(data.errors ? Object.values(data.errors).flat().join(' ') : (data.message || 'Não foi possível concluir a operação.'));
        return data;
    }
    function renderGroups(selected) {
        const term = search.value.trim().toLocaleLowerCase();
        const filtered = groups.filter(item => (item.name + ' ' + item.jid).toLocaleLowerCase().includes(term));
        group.replaceChildren(new Option(filtered.length ? 'Selecione o grupo de destino' : 'Nenhum grupo encontrado', ''));
        filtered.forEach(item => group.add(new Option(item.name + ' · ' + item.jid, item.jid)));
        if (filtered.some(item => item.jid === selected)) group.value = selected;
        group.disabled = !filtered.length;
        state();
    }
    async function loadGroups() {
        const current = ++requestId;
        groups = []; search.value = ''; search.disabled = true; group.disabled = true;
        group.replaceChildren(new Option(instance.value ? 'Carregando grupos…' : 'Escolha a instância primeiro', ''));
        loading = !!instance.value; state();
        if (!instance.value) { feedback.textContent = ''; feedback.className = 'mt-3'; return; }
        notify('Carregando os grupos da instância selecionada…');
        try {
            const url = new URL(form.dataset.groupsUrl, window.location.origin);
            url.searchParams.set('instance_id', instance.value);
            const data = await json(await fetch(url, {headers: {'Accept': 'application/json'}, credentials: 'same-origin', cache: 'no-store'}));
            if (current !== requestId) return;
            groups = data.groups || [];
            const preferred = groups.filter(item => item.name.trim().toLocaleLowerCase() === 'juventude+');
            search.disabled = !groups.length;
            renderGroups(preferred.length === 1 ? preferred[0].jid : '');
            notify(groups.length ? 'Grupos carregados. Confira o grupo e a prévia antes de enviar.' : 'Nenhum grupo disponível nesta instância. Confira se a conta participa do grupo Juventude+.');
        } catch (error) {
            if (current !== requestId) return;
            group.replaceChildren(new Option('Não foi possível carregar os grupos', ''));
            notify(error.message);
        } finally {
            if (current === requestId) { loading = false; state(); }
        }
    }
    instance.addEventListener('change', loadGroups);
    refresh.addEventListener('click', loadGroups);
    search.addEventListener('input', () => renderGroups(group.value));
    group.addEventListener('change', state);
    form.addEventListener('submit', async function (event) {
        event.preventDefault();
        if (submit.disabled || !form.reportValidity()) return;
        const destination = group.options[group.selectedIndex].text;
        if (!window.confirm('Enviar a prévia do Top 5 para o grupo ' + destination + '?')) return;
        const payload = new FormData(form);
        sending = true; form.querySelector('fieldset').disabled = true; state();
        notify('Enviando Top 5…');
        try {
            const data = await json(await fetch(form.action, {method: 'POST', headers: {'Accept': 'application/json'}, credentials: 'same-origin', body: payload}));
            sent = true; notify(data.message, true);
        } catch (error) {
            notify(error.message + ' Se o envio ficou sem confirmação, confira o grupo e o histórico antes de tentar novamente.');
        } finally {
            sending = false; form.querySelector('fieldset').disabled = sent; state();
        }
    });
})();
</script>
@endpush
