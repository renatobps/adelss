<?php

namespace App\Services;

use App\Models\Cartela;
use App\Models\Rifa;
use GdImage;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class RifaCartelaImagemService
{
    public function gerar(Rifa $rifa, Cartela $cartela): string
    {
        if (! function_exists('imagettftext')) {
            throw new RuntimeException('O PHP precisa da extensão GD com FreeType para gerar as cartelas.');
        }

        $fundo = Storage::disk('local')->get($rifa->modelo_cartela);
        $imagem = is_string($fundo) ? @imagecreatefromstring($fundo) : false;
        if (! $imagem instanceof GdImage) {
            throw new RuntimeException('O modelo da cartela está indisponível ou corrompido.');
        }

        $largura = imagesx($imagem);
        $altura = imagesy($imagem);
        $numeros = $cartela->loadMissing('numeros')->numeros->sortBy(fn ($numero) => (int) $numero->numero)->values();
        $linhas = max(1, (int) ceil($numeros->count() / 10));
        $passoY = min($altura * .053, $altura * .215 / $linhas);
        $diametro = (int) min($largura * .078, $passoY * .87);

        $branco = imagecolorallocate($imagem, 255, 255, 255);
        $dourado = imagecolorallocate($imagem, 255, 187, 83);
        $marrom = imagecolorallocate($imagem, 125, 77, 28);

        foreach ($numeros as $indice => $numero) {
            $x = (int) ($largura * (.068 + .096 * ($indice % 10)));
            $y = (int) ($altura * .438 + $diametro / 2 + intdiv($indice, 10) * $passoY);
            imagefilledellipse($imagem, $x, $y, $diametro, $diametro, $dourado);
            $borda = max(2, (int) round($largura * .006));
            imagefilledellipse($imagem, $x, $y, $diametro - $borda, $diametro - $borda, $branco);
            $this->texto($imagem, (string) $numero->numero, $x, $y, $diametro * .8, max(5, (int) ($diametro * .29)), $marrom, true);
        }

        $this->texto($imagem, (string) $rifa->pix_chave, (int) ($largura * .439), (int) ($altura * .898), $largura * .410, (int) ($largura * .035), $branco);
        $this->texto($imagem, (string) $rifa->pix_recebedor, (int) ($largura * .359), (int) ($altura * .939), $largura * .490, (int) ($largura * .035), $branco);

        ob_start();
        try {
            if (! imagepng($imagem)) {
                throw new RuntimeException('Não foi possível gerar o PNG da cartela.');
            }

            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    private function texto(GdImage $imagem, string $texto, int $x, int $y, float $largura, int $tamanho, int $cor, bool $centrado = false): void
    {
        if ($texto === '') {
            return;
        }

        $fonte = base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSans-Bold.ttf');
        do {
            $caixa = imagettfbbox($tamanho, 0, $fonte, $texto);
            $larguraTexto = $caixa[2] - $caixa[0];
            if ($larguraTexto <= $largura || $tamanho <= 1) {
                break;
            }
            $tamanho--;
        } while (true);

        imagettftext($imagem, $tamanho, 0, $x - $caixa[0] - ($centrado ? intdiv($larguraTexto, 2) : 0), $y - intdiv($caixa[1] + $caixa[7], 2), $cor, $fonte, $texto);
    }
}
