<?php

namespace App\Http\Controllers\Midia;

use App\Http\Controllers\Controller;
use App\Models\PresentationCertificate;
use App\Services\PresentationCertificateRenderer;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;

class PresentationCertificateController extends Controller
{
    public function create()
    {
        return view('midia.documentos.index');
    }

    public function download(Request $request, PresentationCertificateRenderer $renderer)
    {
        $rules = $this->certificateRules('required');
        $rules['birth_date'][] = 'before_or_equal:today';
        $rules['presentation_date'][] = 'after_or_equal:birth_date';
        $rules['format'] = ['required', 'in:pdf,png'];
        $data = $request->validate($rules, [], [
            'baby_name' => 'nome do bebê',
            'birth_date' => 'data de nascimento',
            'mother_name' => 'nome da mãe',
            'father_name' => 'nome do pai',
            'presentation_date' => 'data da apresentação',
            'sex' => 'sexo do bebê',
            'format' => 'formato',
        ]);

        $format = $data['format'];
        unset($data['format']);
        $data['mother_name'] = $data['mother_name'] ?? null;
        $data['father_name'] = $data['father_name'] ?? null;
        ksort($data);
        $fingerprint = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
        $certificate = PresentationCertificate::where('fingerprint', $fingerprint)->first();
        if (! $certificate) {
            $certificate = PresentationCertificate::firstOrCreate(['fingerprint' => $fingerprint], [
                'baby_name' => $data['baby_name'],
                'birth_date' => $data['birth_date'],
                'presentation_date' => $data['presentation_date'],
                'png_base64' => base64_encode($renderer->render($data)),
            ]);
        }

        return $this->certificateResponse($certificate, $format);
    }

    public function history(Request $request)
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:120']]);
        $search = $data['q'] ?? '';
        $certificates = PresentationCertificate::query()
            ->select(['id', 'baby_name', 'birth_date', 'presentation_date', 'created_at'])
            ->when($search !== '', fn ($query) => $query->where('baby_name', 'like', '%' . $search . '%'))
            ->latest('id')
            ->paginate(15)
            ->withQueryString();

        return view('midia.documentos.history', compact('certificates', 'search'));
    }

    public function reissue(PresentationCertificate $certificate, string $format)
    {
        return $this->certificateResponse($certificate, $format);
    }

    private function certificateResponse(PresentationCertificate $certificate, string $format)
    {
        $filename = "certificado-de-apresentacao-{$certificate->id}.{$format}";
        $contentType = 'image/png';
        $content = base64_decode($certificate->png_base64, true);

        if ($format === 'pdf') {
            $width = 842;
            $height = $width * PresentationCertificateRenderer::HEIGHT / PresentationCertificateRenderer::WIDTH;
            $image = 'data:image/png;base64,' . $certificate->png_base64;
            $content = Pdf::loadView('midia.documentos.certificate-pdf', compact('image', 'width', 'height'))
                ->setPaper([0, 0, $width, $height])
                ->output();
            $contentType = 'application/pdf';
        }

        return response($content, 200, [
            'Content-Type' => $contentType,
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function preview(Request $request, PresentationCertificateRenderer $renderer)
    {
        $data = $request->validate($this->certificateRules('nullable'));

        return response($renderer->render($data, preview: true), 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function certificateRules(string $presence): array
    {
        return [
            'baby_name' => [$presence, 'string', 'max:120'],
            'birth_date' => [$presence, 'date_format:Y-m-d'],
            'mother_name' => ['nullable', 'string', 'max:120'],
            'father_name' => ['nullable', 'string', 'max:120'],
            'presentation_date' => [$presence, 'date_format:Y-m-d'],
            'sex' => [$presence, 'in:feminino,masculino'],
        ];
    }
}
