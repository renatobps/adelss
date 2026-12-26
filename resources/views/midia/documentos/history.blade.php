@extends('layouts.porto')

@section('title', 'Certificados emitidos — Mídia')
@section('page-title', 'Certificados emitidos')

@section('breadcrumbs')
    <li><span>Mídia</span></li>
    <li><a href="{{ route('midia.documentos.index') }}">Documentos</a></li>
    <li><span>Certificados emitidos</span></li>
@endsection

@section('content')
    <section class="card">
        <header class="card-header d-flex flex-wrap gap-2 align-items-center justify-content-between">
            <h2 class="card-title mb-0">Certificados emitidos</h2>
            <a href="{{ route('midia.documentos.index') }}" class="btn btn-primary">Emitir certificado</a>
        </header>
        <div class="card-body">
            <form action="{{ route('midia.documentos.certificados.history') }}" method="GET" class="mb-3">
                <label for="certificate-search" class="form-label">Nome do bebê</label>
                <div class="d-flex flex-wrap gap-2">
                    <input id="certificate-search" name="q" type="search" value="{{ $search }}"
                           maxlength="120" class="form-control w-auto">
                    <button type="submit" class="btn btn-outline-primary">Buscar</button>
                    @if($search !== '')
                        <a href="{{ route('midia.documentos.certificados.history') }}" class="btn btn-link">Limpar</a>
                    @endif
                </div>
            </form>
            <div class="table-responsive">
                <table class="table align-middle">
                    <thead>
                        <tr>
                            <th scope="col">Nome do bebê</th>
                            <th scope="col">Nascimento</th>
                            <th scope="col">Apresentação</th>
                            <th scope="col">Emissão</th>
                            <th scope="col">Segunda via</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($certificates as $certificate)
                            <tr>
                                <th scope="row">{{ $certificate->baby_name }}</th>
                                <td>{{ $certificate->birth_date->format('d/m/Y') }}</td>
                                <td>{{ $certificate->presentation_date->format('d/m/Y') }}</td>
                                <td>{{ $certificate->created_at->format('d/m/Y') }}</td>
                                <td>
                                    <div class="d-flex gap-2">
                                        @foreach(['pdf', 'png'] as $format)
                                            <a class="btn btn-sm btn-outline-primary"
                                               href="{{ route('midia.documentos.certificados.reissue', [$certificate, $format]) }}"
                                               aria-label="Baixar segunda via em {{ strtoupper($format) }} de {{ $certificate->baby_name }}">
                                                {{ strtoupper($format) }}
                                            </a>
                                        @endforeach
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="text-muted">
                                    {{ $search === '' ? 'Nenhum certificado emitido.' : 'Nenhum certificado encontrado para este nome.' }}
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $certificates->links() }}
        </div>
    </section>
@endsection
