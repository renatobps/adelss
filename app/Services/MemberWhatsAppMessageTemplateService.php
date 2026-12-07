<?php

namespace App\Services;

use App\Models\Department;
use App\Models\Member;
use App\Models\Rifa;
use Illuminate\Validation\ValidationException;

class MemberWhatsAppMessageTemplateService
{
    public function variaveis(Department|Rifa $contexto): array
    {
        $comuns = [
            '{nome}' => 'Nome completo do destinatário',
            '{primeiro_nome}' => 'Primeiro nome do destinatário',
            '{telefone}' => 'Telefone do destinatário',
            '{data}' => 'Data atual (dia/mês/ano)',
            '{dia}' => 'Dia atual do mês',
        ];

        if ($contexto instanceof Department) {
            return $comuns + ['{departamento}' => 'Nome do departamento'];
        }

        return array_replace($comuns, (new RifaCartelaMensagemService())->variaveis(), [
            '{cartelas}' => 'Identificação das cartelas atribuídas ao vendedor nesta rifa',
            '{quantidade_cartelas}' => 'Quantidade de cartelas atribuídas ao vendedor nesta rifa',
        ]);
    }

    public function gerar(string $template, Member $destinatario, Department|Rifa $contexto): string
    {
        preg_match_all('/\{[a-z_][a-z0-9_]*\}/i', $template, $matches);
        $invalidas = array_diff($matches[0], array_keys($this->variaveis($contexto)));
        if ($invalidas) {
            throw ValidationException::withMessages(['message' => 'Variáveis não reconhecidas: '.implode(', ', array_unique($invalidas)).'. Use as opções exibidas na tela.']);
        }

        $nome = trim($destinatario->name);
        $valores = [
            '{nome}' => $destinatario->name,
            '{primeiro_nome}' => preg_split('/\s+/u', $nome)[0] ?? '',
            '{telefone}' => (string) $destinatario->phone,
            '{data}' => now()->format('d/m/Y'),
            '{dia}' => now()->format('d'),
        ];
        if ($contexto instanceof Department) {
            $valores['{departamento}'] = $contexto->name;
        } else {
            $valores += [
                '{rifa}' => $contexto->nome,
                '{valor_numero}' => 'R$ '.number_format((float) $contexto->valor_numero, 2, ',', '.'),
                '{data_sorteio}' => $contexto->data_sorteio?->format('d/m/Y') ?? 'A definir',
                '{chave_pix}' => $contexto->pix_chave ?? '',
                '{recebedor_pix}' => $contexto->pix_recebedor ?? '',
            ];
            if (str_contains($template, '{cartelas}') || str_contains($template, '{quantidade_cartelas}')) {
                $cartelas = $contexto->cartelas()->where('vendedor_id', $destinatario->id)->orderBy('id')->pluck('identificador');
                $valores['{cartelas}'] = $cartelas->isEmpty() ? 'Nenhuma cartela atribuída' : $cartelas->implode(', ');
                $valores['{quantidade_cartelas}'] = (string) $cartelas->count();
            }
        }

        // A name containing braces is data, never another template to evaluate.
        $mensagem = strtr($template, $valores);
        if (mb_strlen($mensagem) > 4000) {
            throw ValidationException::withMessages(['message' => 'A mensagem ultrapassa 4.000 caracteres após preencher as variáveis. Reduza o texto ou a lista de cartelas.']);
        }

        return $mensagem;
    }
}
