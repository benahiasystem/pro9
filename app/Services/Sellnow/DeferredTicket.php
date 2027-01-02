<?php

namespace App\Services\Sellnow;

use App\CoreFacturalo\Facturalo;
use App\CoreFacturalo\Helpers\Storage\StorageDocument;
use App\Http\Controllers\Tenant\SaleNoteController;
use App\Models\Tenant\{Document, Establishment, SaleNote, SellnowSale};

/** Short-lived proof of the exact local ticket render, never a second PDF store. */
final class DeferredTicket
{
    use StorageDocument;

    private const MAX_AGE = 120;

    public function render(Document|SaleNote $document, bool $narrow = false): string
    {
        $format = $narrow ? 'ticket_58' : 'ticket';
        $revision = $this->revision($document, $format);
        // Use the same establishment template and layout as result.data.print_ticket.
        $bytes = $document instanceof Document
            ? (new Facturalo())->createPdf($document, 'invoice', $format, 'string')
            : app(SaleNoteController::class)->createPdf($document, $format, $document->filename, 'string');
        $this->uploadStorage($document->filename, $bytes, $document instanceof Document ? 'pdf' : 'sale_note');

        return hash('sha256', $revision.$bytes);
    }

    public function read(SellnowSale $sale, ?Document $invoice, array $result, bool $narrow = false): ?string
    {
        $pdf = $sale->effects['pdf'] ?? [];
        if ($narrow !== (($pdf['ticket_width'] ?? null) === 58)) return null;
        $format = $narrow ? 'ticket_58' : 'ticket';
        $age = time() - ($pdf['finished_at'] ?? 0);
        if ($sale->status !== 'confirmed' || ($pdf['status'] ?? null) !== 'confirmed'
            || empty($pdf['ticket_hash']) || $age < 0 || $age > self::MAX_AGE
            || empty($result['print_ticket']) || SaleOperations::actions($sale->envelope['payload'])['format_pdf'] !== 'ticket') {
            return null;
        }

        if ($sale->kind === 'document') {
            if (!$invoice || ($result['pdf_downloads']['ticket']['available'] ?? false) !== true
                || $invoice->document_type_id !== '01' || !in_array($invoice->fiscal_emission_mode, ['free_form','fiscal_machine'], true)
                || $invoice->control_number || !empty($invoice->emission->response['free_form_control'])) return null;
            $document = $invoice;
        } elseif ($sale->kind === 'sale_note') {
            $document = SaleNote::find($sale->sale_note_id);
            if (!$document || (auth()->user()->type !== 'admin'
                && (string) $document->establishment_id !== (string) auth()->user()->establishment_id)) return null;
        } else {
            return null;
        }

        if ((string) $document->user_id !== (string) auth()->id() || (string) $document->id !== (string) $result['id']
            || !$document->hasAcceptedState() || $document->state_type_id === '13'
            || $document->getUrlPrintByFormat($format) !== $result['print_ticket']) return null;

        // A later reprint in a different format can overwrite the same tenant file.
        $bytes = $this->getStorage($document->filename, $document instanceof Document ? 'pdf' : 'sale_note');
        if (!is_string($bytes) || !str_starts_with($bytes, '%PDF-')
            || !hash_equals($pdf['ticket_hash'], hash('sha256', $this->revision($document, $format).$bytes))) return null;

        return base64_encode($bytes);
    }

    private function revision(Document|SaleNote $document, string $format): string
    {
        $rows = static fn ($models) => $models->map(fn ($model) => $model->getRawOriginal())->all();
        return hash('sha256', serialize([
            $format, $document->getTable(), $document->getRawOriginal(),
            $rows($document->items), $rows($document->payments),
            Establishment::whereKey($document->establishment_id)->value('template_ticket_pdf'),
            config('tenant.enabled_template_ticket_70'), config('tenant.enabled_template_ticket_80'),
        ]));
    }
}
