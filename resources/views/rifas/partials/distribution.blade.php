@can('update', $rifa)
<section class="card mb-3">
    <header class="card-header"><h2 class="card-title">Distribuição e novos números</h2></header>
    <div class="card-body">
        <p>Departamento: <strong>{{ $rifa->department?->name ?? 'Não selecionado' }}</strong></p>
        <p>Vendedores adicionados individualmente: <strong>{{ $rifa->vendedoresSelecionados()->count() }}</strong>. <a href="{{ route('rifas.edit', $rifa) }}">Adicionar ou editar membros</a></p>
        @if($rifa->status === 'ativa')
            @if($rifa->temDistribuicaoAutomatica())
                <form method="POST" action="{{ route('rifas.cartelas.distribuir', $rifa) }}" class="mb-3">
                    @csrf
                    <button class="btn btn-outline-primary" type="submit">Distribuir cartelas disponíveis</button>
                    <p class="small text-muted mt-2">Atribui somente cartelas sem vendedor e com todos os números disponíveis. As cartelas já distribuídas e as vendas existentes serão preservadas.</p>
                </form>
            @else
                <p class="text-muted">Escolha um departamento ou selecione vendedores da lista de membros em “Editar”.</p>
            @endif
            <form method="POST" action="{{ route('rifas.numeros.adicionar', $rifa) }}" class="row g-2 align-items-end">
                @csrf
                <div class="col-12 col-md-4">
                    <label for="rifa-more-numbers" class="form-label">Quantidade de novos números</label>
                    <input id="rifa-more-numbers" name="quantidade" type="number" min="1" max="100000" required class="form-control @error('quantidade') is-invalid @enderror" value="{{ old('quantidade') }}" style="min-height:44px">
                    @error('quantidade')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-12 col-md-5">
                    <label for="rifa-new-numbers-seller" class="form-label">Vendedor dos novos números</label>
                    <select id="rifa-new-numbers-seller" name="vendedor_id" class="form-control @error('vendedor_id') is-invalid @enderror" aria-describedby="rifa-new-numbers-help" style="min-height:44px">
                        <option value="">{{ $rifa->temDistribuicaoAutomatica() ? 'Distribuir automaticamente entre os vendedores' : 'Sem vendedor — atribuir depois' }}</option>
                        @foreach($vendedoresParaNovosNumeros as $vendedor)
                            <option value="{{ $vendedor->id }}" @selected((string) old('vendedor_id') === (string) $vendedor->id)>{{ $vendedor->name }}</option>
                        @endforeach
                    </select>
                    @error('vendedor_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-12 col-md-3"><button type="submit" class="btn btn-primary w-100 text-wrap" style="min-height:44px">Adicionar números e gerar cartelas</button></div>
                <p class="small text-muted mb-0" id="rifa-new-numbers-help">Ao escolher um vendedor, todas as cartelas deste novo lote serão atribuídas a ele. Os números continuam disponíveis para venda e a sequência atual é mantida, até o limite de 100.000. As cartelas já atribuídas e as vendas anteriores são preservadas.</p>
                @if($vendedoresParaNovosNumeros->isEmpty())
                    <p class="small text-muted mb-0">Não há vendedores ativos disponíveis. <a href="{{ route('rifas.edit', $rifa) }}">Adicione vendedores à rifa</a> para escolher o responsável pelo novo lote.</p>
                @endif
            </form>
        @else
            <p class="text-muted mb-0">A distribuição e a inclusão de números estão disponíveis apenas para rifas ativas.</p>
        @endif
    </div>
</section>
@endcan
