<?php

namespace App\CoreFacturalo;

use Mpdf\HTMLParserMode;
use App\Support\Pdf\Mpdf;

final class TicketPdf
{
    public static function saleNoteWidth(string $format): int
    {
        return $format === 'ticket_58' ? 56 : (config('tenant.enabled_template_ticket_80') ? 76 : 78);
    }

    public static function saleNote(Mpdf $pdf, array $config, string $stylesheet, string $html, ?string $footer): Mpdf
    {
        $render = static function (Mpdf $page) use ($stylesheet, $html, $footer) {
            $page->WriteHTML($stylesheet, HTMLParserMode::HEADER_CSS);
            $page->WriteHTML($html, HTMLParserMode::HTML_BODY);
            if ($footer) {
                $page->WriteHTML($footer, HTMLParserMode::HTML_BODY);
            }
        };
        $render($pdf);

        return self::fit($pdf, $config, $render);
    }

    public static function fit(Mpdf $pdf, array $ticketConfig, callable $render): Mpdf
    {
        // Measure the full receipt before adding any separate dispatch pages.
        // A wrapped description can make the initial estimate too short.
        for ($attempt = 0; $pdf->page > 1 && $attempt < 3; $attempt++) {
            $ticketConfig['format'][1] *= $pdf->page;
            $pdf = new Mpdf($ticketConfig);
            $render($pdf);
        }
        if ($pdf->page !== 1 || $pdf->y <= 0) {
            return $pdf;
        }

        // Render again at the measured height so mPDF positions text and images
        // relative to the final page, leaving 2 mm below the last line.
        $ticketConfig['format'][1] = ceil($pdf->y * 10) / 10 + 2;
        $fitted = new Mpdf($ticketConfig);
        $render($fitted);

        return $fitted->page === 1 ? $fitted : $pdf;
    }
}
