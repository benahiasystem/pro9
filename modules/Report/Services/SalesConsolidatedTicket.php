<?php

namespace Modules\Report\Services;

use Barryvdh\DomPDF\Facade\Pdf;
use setasign\Fpdi\Fpdi;
use setasign\Fpdi\PdfParser\StreamReader;

final class SalesConsolidatedTicket
{
    // PDF page limit in points. Longer rolls continue on the next page.
    private const MAX_HEIGHT = 14400;
    private const POINTS_PER_MM = 72 / 25.4;

    public function __construct(private bool $wide, private array $data)
    {
    }

    public function output(): string
    {
        $width = ($this->wide ? 80 : 58) * self::POINTS_PER_MM;
        $view = 'report::sales_consolidated.report_pdf_totals_ticket'.($this->wide ? '_80' : '');
        $pdf = Pdf::loadView($view, $this->data)->setPaper([0, 0, $width, self::MAX_HEIGHT]);
        $heights = [];
        $pdf->getDomPDF()->setCallbacks([[
            'event' => 'end_frame',
            'f' => static function ($frame, $canvas) use (&$heights) {
                if ($frame->get_node()->nodeName === 'body') {
                    $bottom = $frame->get_position('y') + $frame->get_margin_height();
                    $heights[$canvas->get_page_number()] = min(self::MAX_HEIGHT, $bottom + 3 * self::POINTS_PER_MM);
                }
            },
        ]]);

        // Keep the original vector content at 1:1, trimming only unused paper below each page.
        $ticket = new Fpdi('P', 'pt');
        $pages = $ticket->setSourceFile(StreamReader::createByString($pdf->output()));
        for ($page = 1; $page <= $pages; $page++) {
            $height = $heights[$page] ?? self::MAX_HEIGHT;
            $ticket->AddPage($height < $width ? 'L' : 'P', [$width, $height]);
            $ticket->useTemplate($ticket->importPage($page), 0, 0);
        }

        return $ticket->Output('S');
    }
}
