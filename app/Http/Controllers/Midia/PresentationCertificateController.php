<?php

namespace App\Http\Controllers\Midia;

use App\Http\Controllers\Controller;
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

        $png = $renderer->render($data);
        $filename = 'certificado-de-apresentacao.' . $data['format'];
        $contentType = 'image/png';
        $content = $png;

        if ($data['format'] === 'pdf') {
            $width = 842;
            $height = $width * PresentationCertificateRenderer::HEIGHT / PresentationCertificateRenderer::WIDTH;
            $image = 'data:image/png;base64,' . base64_encode($png);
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
