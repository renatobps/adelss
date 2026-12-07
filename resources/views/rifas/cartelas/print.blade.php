<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <title>Impressão de cartelas - {{ $rifa->nome }}</title>
    <style>
        body { font-family: Arial, sans-serif; margin: 20px; }
        .cartela { page-break-inside: avoid; border: 1px solid #333; margin-bottom: 20px; padding: 10px; }
        .grid { display: grid; grid-template-columns: repeat(5, 1fr); gap: 6px; }
        .item { border: 1px solid #ccc; text-align: center; padding: 8px; }
    </style>
</head>
<body>
    @if($rifa->modelo_cartela)
        <style>
            .cartela-modelo { display: block; width: min(100%, 108mm); height: auto; margin: 0 auto 5mm; break-inside: avoid; }
        </style>
        @foreach($cartelas as $cartela)
            <img class="cartela-modelo" src="{{ route('rifas.cartelas.pdf', [$rifa, $cartela, 'visualizar' => 1]) }}" alt="Cartela {{ $cartela->identificador }}">
        @endforeach
    @else
    <h2>{{ $rifa->nome }}</h2>
    <p>Data do sorteio: {{ optional($rifa->data_sorteio)->format('d/m/Y') ?: 'Não definida' }}</p>

    @foreach($cartelas as $cartela)
        <div class="cartela">
            <h3>{{ $cartela->identificador }}</h3>
            @include('rifas.partials.pix')
            <p>Vendedor: {{ $cartela->vendedor?->name ?? 'Não atribuído' }} | Valor por número: R$ {{ number_format((float) $rifa->valor_numero, 2, ',', '.') }}</p>
            <div class="grid">
                @foreach($cartela->numeros as $numero)
                    <div class="item">{{ $numero->numero }}</div>
                @endforeach
            </div>
        </div>
    @endforeach

    @endif
    <script>window.addEventListener('load', () => window.print());</script>
</body>
</html>
