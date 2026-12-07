<?php

namespace App\Services;

use App\Models\Rifa;
use Illuminate\Support\Collection;

class RifaRankingService
{
    public function top5(Rifa $rifa): Collection
    {
        return $rifa->numeros()
            ->leftJoin('members', 'members.id', '=', 'numeros_rifa.vendedor_id')
            ->where('numeros_rifa.status', 'vendido')
            ->whereNotNull('numeros_rifa.vendedor_id')
            ->selectRaw('numeros_rifa.vendedor_id, members.name as nome, COUNT(*) as quantidade')
            ->groupBy('numeros_rifa.vendedor_id', 'members.name')
            ->orderByDesc('quantidade')->orderBy('members.name')->orderBy('numeros_rifa.vendedor_id')
            ->limit(5)->get()
            ->map(fn ($item): array => [
                'nome' => $item->nome ?? 'Vendedor #'.$item->vendedor_id,
                'quantidade' => (int) $item->quantidade,
            ]);
    }

    public function mensagem(Rifa $rifa, Collection $ranking): string
    {
        $linhas = ["🏆 TOP 5 EM VENDAS", $rifa->nome, '', 'Ranking por números vendidos:'];
        foreach ($ranking as $indice => $item) {
            $quantidade = $item['quantidade'];
            $linhas[] = ($indice + 1).'º — '.$item['nome'].' · '.$quantidade.' '.($quantidade === 1 ? 'número vendido' : 'números vendidos');
        }
        $linhas[] = '';
        $linhas[] = 'Parabéns aos vendedores! 👏';

        return implode("\n", $linhas);
    }
}
