<?php

namespace App\Services;

use GdImage;
use Illuminate\Support\Carbon;
use RuntimeException;

class PresentationCertificateRenderer
{
    public const WIDTH = 2000;

    public const HEIGHT = 1429;

    public function render(array $data, bool $preview = false): string
    {
        if (! function_exists('imagettftext')) {
            throw new RuntimeException('A emissão de certificados requer PHP GD com FreeType.');
        }

        $female = ($data['sex'] ?? null) === 'feminino';
        $theme = $female ? 'rosa' : 'azul';
        $image = imagecreatefrompng(resource_path("midia/certificados/{$theme}.png"));
        if (! $image instanceof GdImage) {
            throw new RuntimeException('O modelo do certificado está indisponível.');
        }

        $ink = imagecolorallocate($image, 26, 29, 34);
        $line = imagecolorallocate($image, 156, 156, 156);
        $birth = isset($data['birth_date'])
            ? Carbon::parse($data['birth_date'])->format('d/m/Y')
            : '___/___/_____';
        $presentation = isset($data['presentation_date'])
            ? Carbon::parse($data['presentation_date'])->locale('pt_BR')->isoFormat('D [de] MMMM [de] YYYY')
            : 'Data da apresentação';

        $this->text($image, 'Certificamos que', 1000, 487, 900, 27, $ink);
        $this->text($image, $data['baby_name'] ?? 'Nome do bebê', 1000, 548, 1180, 39, $ink, true);
        $parents = array_values(array_filter([
            $data['mother_name'] ?? null,
            $data['father_name'] ?? null,
        ], fn ($name) => filled($name)));
        $birthText = ($female ? 'Nascida' : 'Nascido') . " no dia {$birth}";
        if ($parents !== []) {
            $birthText .= $female ? ', filha amada e esperada de' : ', filho amado e esperado de';
        }
        $this->text($image, $birthText, 1000, 642, 1130, 26, $ink);
        if (count($parents) === 2) {
            $this->text($image, $parents[0], 691, 724, 555, 26, $ink, true);
            $this->text($image, 'e', 1000, 724, 45, 26, $ink);
            $this->text($image, $parents[1], 1309, 724, 555, 26, $ink, true);
        } elseif (count($parents) === 1) {
            $this->text($image, $parents[0], 1000, 724, 1120, 26, $ink, true);
        }

        $presented = $female ? 'Foi apresentada' : 'Foi apresentado';
        $this->text($image, $presented . ' ao Senhor Jesus Cristo,', 1000, 891, 1020, 25, $ink, true);
        $this->text($image, 'conforme a palavra de Deus em Lucas 2:22.', 1000, 939, 1020, 25, $ink);
        $this->text($image, $presentation, 1000, 1078, 850, 27, $ink);

        imagefilledrectangle($image, 550, 1210, 891, 1212, $line);
        imagefilledrectangle($image, 1110, 1210, 1451, 1212, $line);
        $this->text($image, 'Pr. Rodrigo Barbosa', 721, 1234, 341, 21, $ink);
        $this->text($image, 'Pra. Sheila Carmen', 1281, 1234, 341, 21, $ink);

        if ($preview) {
            $scaled = imagescale($image, 1000);
            if (! $scaled instanceof GdImage) {
                throw new RuntimeException('Não foi possível redimensionar a prévia do certificado.');
            }
            $image = $scaled;
        }

        ob_start();
        try {
            if (! imagepng($image)) {
                throw new RuntimeException('Não foi possível gerar o certificado em PNG.');
            }

            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    private function text(GdImage $image, string $text, int $x, int $y, int $width, int $size, int $color, bool $bold = false): void
    {
        $font = base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSans' . ($bold ? '-Bold' : '') . '.ttf');
        do {
            $box = imagettfbbox($size, 0, $font, $text);
            $textWidth = $box[2] - $box[0];
            if ($textWidth <= $width || $size <= 1) {
                break;
            }
            $size--;
        } while (true);

        imagettftext($image, $size, 0, $x - $box[0] - intdiv($textWidth, 2), $y - intdiv($box[1] + $box[7], 2), $color, $font, $text);
    }
}
