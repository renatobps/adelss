<?php

namespace App\Services;

use App\Models\Member;
use App\Models\Rifa;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Collection;

class RifaCartelaWhatsappService
{
    public function __construct(private WhatsAppService $whatsapp, private RifaCartelaMensagemService $mensagens, private RifaCartelaImagemService $imagens) {}

    public function enviar(Rifa $rifa, Member $vendedor, Collection $cartelas, string $tipoMensagem = 'padrao', ?string $instanceId = null): array
    {
        if ($cartelas->isEmpty() || $cartelas->contains(fn ($c) => (int) $c->rifa_id !== (int) $rifa->id || (int) $c->vendedor_id !== (int) $vendedor->id)) {
            return ['success' => false, 'message' => 'Nenhuma cartela válida para este vendedor nesta rifa.'];
        }
        if (empty($vendedor->phone)) return ['success' => false, 'message' => 'O vendedor não possui telefone cadastrado.'];
        $legenda = $this->mensagens->gerar($rifa, $vendedor, $cartelas, $tipoMensagem);
        if ($instanceId === null && !$this->whatsapp->isConfigurado()) return ['success' => false, 'message' => 'Configure a conexão WhatsApp antes de enviar as cartelas.'];
        $path = null;
        try {
            if ($rifa->modelo_cartela) {
                $enviadas = 0;
                foreach ($cartelas as $cartela) {
                    $path = tempnam(sys_get_temp_dir(), 'rifa-cartela-');
                    if ($path === false || file_put_contents($path, $this->imagens->gerar($rifa, $cartela)) === false) {
                        throw new \RuntimeException('Falha ao gravar a imagem da cartela.');
                    }

                    $nome = 'rifa-'.$rifa->id.'-cartela-'.$cartela->id.'.png';
                    $arquivo = new \Illuminate\Http\UploadedFile($path, $nome, 'image/png', test: true);
                    $legendaCartela = $enviadas === 0 ? $legenda : '';
                    $resultado = $instanceId === null
                        ? $this->whatsapp->enviarMidiaArquivo($vendedor->phone, $arquivo, 'image', false, $nome, $legendaCartela)
                        : $this->whatsapp->enviarArquivoNaInstancia($instanceId, $vendedor->phone, $path, $nome, $legendaCartela, imagem: true);
                    unlink($path);
                    $path = null;

                    if (! ($resultado['success'] ?? false)) {
                        return ['success' => false, 'message' => $enviadas.' cartela(s) enviada(s). '.($resultado['error'] ?? 'O WhatsApp não confirmou a próxima imagem.')];
                    }

                    $cartela->update(['whatsapp_enviado_em' => now()]);
                    $enviadas++;
                }

                return ['success' => true, 'message' => 'Cartelas enviadas ao WhatsApp de '.$vendedor->name.'.'];
            }

            $cartelas->load(['vendedor', 'numeros' => fn ($q) => $q->orderBy('numeros_rifa.id')]);
            $cartela = $cartelas->count() === 1 ? $cartelas->first() : null;
            $fileName = 'rifa-'.$rifa->id.($cartela ? '-cartela-'.$cartela->id : '-vendedor-'.$vendedor->id).'.pdf';
            $path = tempnam(sys_get_temp_dir(), 'rifa-cartela-');
            if ($path === false) throw new \RuntimeException('Falha ao criar arquivo temporário da cartela.');
            $pdf = Pdf::loadView('rifas.cartelas.pdf', compact('rifa', 'cartela', 'cartelas'))->setPaper('a4');
            if (file_put_contents($path, $pdf->output()) === false) throw new \RuntimeException('Falha ao gravar cartela temporária.');
            $result = $instanceId === null
                ? $this->whatsapp->enviarDocumentoArquivo($vendedor->phone, $path, $fileName, $legenda)
                : $this->whatsapp->enviarArquivoNaInstancia($instanceId, $vendedor->phone, $path, $fileName, $legenda, imagem: false);
            if (!($result['success'] ?? false)) return ['success' => false, 'message' => $result['error'] ?? 'O WhatsApp não confirmou o envio. Confira a conexão antes de reenviar.'];
            $rifa->cartelas()->whereIn('id', $cartelas->modelKeys())->update(['whatsapp_enviado_em' => now()]);
            return ['success' => true, 'message' => 'Cartelas enviadas ao WhatsApp de '.$vendedor->name.'.'];
        } catch (\Throwable $e) {
            report($e);
            return ['success' => false, 'message' => 'Não foi possível enviar. Confira a conexão WhatsApp antes de tentar novamente.'];
        } finally {
            if (is_string($path) && is_file($path)) unlink($path);
        }
    }
}
