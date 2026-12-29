<?php

use App\CoreFacturalo\TicketPdf;
use App\Support\Pdf\Mpdf;
use Illuminate\Filesystem\Filesystem;

if (PHP_SAPI !== 'cli') {
    exit;
}

require dirname(__DIR__, 2).'/vendor/autoload.php';

$cache = sys_get_temp_dir().'/sab-print-'.bin2hex(random_bytes(10));
mkdir($cache, 0700);
try {
    $options = [
        'tempDir' => $cache,
        'format' => [TicketPdf::saleNoteWidth('ticket_58'), 90],
        'margin_left' => 5, 'margin_right' => 5, 'margin_top' => 3, 'margin_bottom' => 1,
        'default_font' => 'dejavusans',
    ];
    $pdf = TicketPdf::saleNote(new Mpdf($options), $options, <<<'CSS'
        body { text-align:center; font-size:9pt; color:#000 }
        h1 { font-size:16pt; margin:0 }
        .rule { border-top:0.4mm solid black; margin:2mm 0; }
        .sample { font-family:dejavusansmono; font-size:10pt; }
        .small { font-size:8pt }
        CSS, <<<'HTML'
        <h1>SAB</h1>
        <b>PRUEBA DE IMPRESIÓN</b>
        <div class="small">SIN VALOR FISCAL</div>
        <div class="rule"></div>
        <div>Ubuntu · Papel de 58 mm</div>
        <div class="sample">| 0123456789 ABC |</div>
        <div>Á É Í Ó Ú Ñ · Bs. 0,00</div>
        <div class="rule"></div>
        <b>FIN DE PRUEBA</b>
        HTML, null);
    echo $pdf->Output('', 'S');
} finally {
    (new Filesystem())->deleteDirectory($cache);
}
