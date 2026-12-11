<?php

namespace App\Support;

use Dompdf\Dompdf;

/** Rendu PDF serveur (dompdf, aucune ressource distante). */
class PdfDoc
{
    public static function download(string $view, array $data, string $filename, $paper = 'A4')
    {
        $pdf = new Dompdf(['isRemoteEnabled' => false]);
        $pdf->loadHtml(view($view, $data)->render(), 'UTF-8');
        $pdf->setPaper($paper);
        $pdf->render();

        return response($pdf->output(), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$filename.'"', 'Cache-Control' => 'private, no-store']);
    }
}
