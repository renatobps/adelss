@extends('layouts.porto')

@section('title', 'Documentos — Mídia')
@section('page-title', 'Documentos de Mídia')

@section('breadcrumbs')
    <li><span>Mídia</span></li>
    <li><span>Documentos</span></li>
@endsection

@section('content')
    <div class="d-flex justify-content-end mb-3">
        <a href="{{ route('midia.documentos.certificados.history') }}" class="btn btn-outline-primary">
            <i class="bx bx-history" aria-hidden="true"></i> Certificados emitidos
        </a>
    </div>
    <div class="row g-3 align-items-start">
    <div class="col-12 col-xl-5">
    <section class="card">
        <header class="card-header">
            <h2 class="card-title">Certificado de Apresentação</h2>
        </header>
        <div class="card-body">
            @if($errors->any())
                <div class="alert alert-danger" role="alert">
                    <ul class="mb-0">
                        @foreach($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
            <form id="presentation-certificate-form" action="{{ route('midia.documentos.certificado.download') }}"
                  data-preview-url="{{ route('midia.documentos.certificado.preview') }}" method="POST">
                @csrf
                <div class="row g-3">
                    <div class="col-md-8">
                        <label for="baby_name" class="form-label">Nome completo do bebê</label>
                        <input id="baby_name" name="baby_name" type="text" class="form-control"
                               value="{{ old('baby_name') }}" maxlength="120" required>
                    </div>
                    <div class="col-md-4">
                        <label for="sex" class="form-label">Sexo do bebê</label>
                        <select id="sex" name="sex" class="form-select" required>
                            <option value="">Selecione</option>
                            <option value="masculino" @selected(old('sex') === 'masculino')>Masculino · azul</option>
                            <option value="feminino" @selected(old('sex') === 'feminino')>Feminino · rosa</option>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label for="birth_date" class="form-label">Data de nascimento</label>
                        <input id="birth_date" name="birth_date" type="date" class="form-control"
                               value="{{ old('birth_date') }}" max="{{ now()->toDateString() }}" required>
                    </div>
                    <div class="col-md-6">
                        <label for="presentation_date" class="form-label">Data da apresentação</label>
                        <input id="presentation_date" name="presentation_date" type="date" class="form-control"
                               value="{{ old('presentation_date') }}" required>
                    </div>
                    <div class="col-md-6">
                        <label for="mother_name" class="form-label">Nome completo da mãe (opcional)</label>
                        <input id="mother_name" name="mother_name" type="text" class="form-control"
                               value="{{ old('mother_name') }}" maxlength="120">
                    </div>
                    <div class="col-md-6">
                        <label for="father_name" class="form-label">Nome completo do pai (opcional)</label>
                        <input id="father_name" name="father_name" type="text" class="form-control"
                               value="{{ old('father_name') }}" maxlength="120">
                    </div>
                </div>
                <div class="d-flex flex-wrap gap-2 mt-4">
                    <button type="submit" name="format" value="pdf" class="btn btn-primary">
                        <i class="bx bx-download" aria-hidden="true"></i> Baixar PDF
                    </button>
                    <button type="submit" name="format" value="png" class="btn btn-outline-primary">
                        <i class="bx bx-download" aria-hidden="true"></i> Baixar PNG
                    </button>
                </div>
            </form>
        </div>
    </section>
    </div>
    <div class="col-12 col-xl-7">
        <section class="card">
            <header class="card-header">
                <h2 class="card-title">Prévia do certificado</h2>
            </header>
            <div class="card-body">
                <img id="presentation-certificate-preview" class="w-100 h-auto rounded border"
                     width="1000" height="715" alt="Prévia do certificado de apresentação com os dados do formulário" hidden>
                <p id="presentation-certificate-status" class="small text-muted mb-0" role="status"></p>
            </div>
        </section>
    </div>
    </div>
@endsection

@push('scripts')
<script>
    (() => {
        const form = document.getElementById('presentation-certificate-form');
        const image = document.getElementById('presentation-certificate-preview');
        const status = document.getElementById('presentation-certificate-status');
        let timer;
        let pending;
        let imageUrl;

        async function refreshPreview() {
            const request = new AbortController();
            pending = request;
            status.textContent = image.hidden ? 'Carregando prévia…' : '';

            try {
                const response = await fetch(form.dataset.previewUrl, {
                    method: 'POST',
                    headers: { Accept: 'application/json' },
                    body: new FormData(form),
                    signal: request.signal,
                });
                if (!response.ok || !response.headers.get('Content-Type')?.startsWith('image/png')) {
                    throw new Error('Invalid preview response');
                }

                const preview = await response.blob();
                if (request.signal.aborted) {
                    return;
                }

                const previousUrl = imageUrl;
                imageUrl = URL.createObjectURL(preview);
                image.src = imageUrl;
                image.hidden = false;
                status.textContent = '';
                if (previousUrl) {
                    URL.revokeObjectURL(previousUrl);
                }
            } catch {
                if (!request.signal.aborted) {
                    status.textContent = 'Não foi possível atualizar a prévia. Confira os campos preenchidos.';
                }
            }
        }

        function schedulePreview() {
            pending?.abort();
            clearTimeout(timer);
            timer = setTimeout(refreshPreview, 250);
        }

        form.addEventListener('input', schedulePreview);
        form.addEventListener('change', schedulePreview);
        refreshPreview();
    })();
</script>
@endpush
