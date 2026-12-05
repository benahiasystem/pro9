<?php
// ######## INICIO MODALIDAD DE EMISIÓN FISCAL ########

namespace App\Http\Resources\Tenant;

use App\Database\IntegerTransport;
use App\Models\Tenant\Company;
use App\Models\Tenant\Configuration;
use App\Models\Tenant\Document;
use App\Models\Tenant\DocumentItem;
use App\Models\Tenant\Person;
use App\Models\Tenant\SaleNote;
use Illuminate\Http\Resources\Json\JsonResource;

class DocumentResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param  \Illuminate\Http\Request
     * @return array
     */
    public function toArray($request)
    {

        $response_message = null;
        $response_type = null;

        /** @var Document $document */
        $document = $this->resource;

        $nvs = $document->getNvCollection();

        $customer = $document->customer;
        $customer_email = $customer->email;

        /** @var Person $person */
        $person = $document->person;
        $mails = $person->getCollectionData();
        $customer_email=  $mails['optional_email_send'];


        $payments = $document->payments->whereNull('reversed_at');
        $total_payment = \App\Support\Exact\Decimal::represent(\App\Support\Exact\Decimal::sum(
            $payments->map(fn ($payment) => $payment->exactValue('payment'))
        ));
        $balance = $document->exactBalance();
        $creditSettlement = \App\Services\Fiscal\NoteRefund::invoiceSummary($document, $balance);

        $identityDocumentType = optional($person)->identity_document_type;

        $edit = \App\Services\Fiscal\DocumentEditPolicy::view($document);
        $data = [
            ...\App\Services\ThirdPartyInvoicePolicy::view($document),
            ...\App\Services\SpecialTaxRegimePolicy::view($document),
            'can_edit' => $edit['can_edit'],
            'edit_block_reason' => $edit['edit_block_reason'],
            'is_editable' => $edit['can_edit'],
            'note_refunds'=>\App\Services\Fiscal\NoteRefund::view($document),
            'note_adjustments'=>\App\Services\Fiscal\NoteAdjustment::view($document),
            'id' => $document->id,
            'fiscal_environment' => $document->fiscal_environment,
            'fiscal_emission_mode' => $document->fiscal_identity['mode'] ?? $document->fiscal_emission_mode,
            'external_id' => $document->external_id,
            'group_id' => $document->group_id,
            'number' => $document->number_full,
            'fiscal_identity' => $document->fiscal_identity,
            'email_delivery' => \App\Services\Fiscal\HkaMail::view($document),
            'iva_retention' => \App\Services\Fiscal\IvaRetentionService::view($document),
            'islr_retention' => \App\Services\Fiscal\IslrRetentionService::view($document),
                    'fiscal_emission' => \App\Services\Fiscal\DocumentEmissionView::forDocument($document),
            'pdf_downloads' => \App\Services\Fiscal\HkaPdf::view($document, $request->is('api/*')),
            'date_of_issue' => $document->date_of_issue->format('Y-m-d'),
            'customer_email' => $customer_email,
            'download_pdf' => $document->download_external_pdf,
            'print_ticket' => url('')."/print/document/{$document->external_id}/ticket",
            'print_ticket_58' => url('')."/print/document/{$document->external_id}/ticket_58",
            'print_a4' => url('')."/print/document/{$document->external_id}/a4",
            'print_a5' => url('')."/print/document/{$document->external_id}/a5",
            'pdf_a4_filename' => url('')."/print/document/{$document->external_id}/a4/".\App\Services\Fiscal\DocumentFileName::visible($document->filename).".pdf",
            'pdf_a4_data' => [
                "filename_only" => \App\Services\Fiscal\DocumentFileName::visible($document->filename),
                "extension_only" => "pdf"
            ],
            'response_message' => $response_message,
            'response_type' => $response_type,
            'customer_telephone' => optional($document->person)->telephone,
            'message_text' => "Su Factura {$this->number_full} ha sido generada correctamente, puede revisarla en el siguiente enlace: ".url('')."/print/document/{$this->external_id}/".(optional(Configuration::first())->qr_api_pdf_format === 'a4' ? 'a4' : 'ticket')."",
            'sales_note' => $nvs,


            'document_type_id' => $document->document_type_id,
            'document_type_description' => optional($document->document_type)->description,
            'state_type_id' => $document->state_type_id,
            'state_type_description' => optional($document->state_type)->description,
            'customer_name' => optional($customer)->name,
            'customer_number' => format_person_identity_document($customer),
            'customer_identity_document_type_description' => ($customer->identity_document_type_id ?? '') === 'ND' ? $customer->external_identity_type : optional($identityDocumentType)->description,
            'customer_address' => optional($customer)->address ?: optional($person)->address,
            'user_name' => optional($document->user)->name,
            'user_email' => optional($document->user)->email,
            'seller_name' => optional($document->seller)->name ?: optional($document->user)->name,
            'establishment' => $document->establishment,
            'currency_type_id' => $document->currency_type_id,
            'exchange_rate_sale' => $document->exchange_rate_sale,
            'total_taxed' => $document->total_taxed,
            'total_exportation' => $document->total_exportation,
            'exportation' => \App\Services\ExportInvoicePolicy::isExport($document->invoice->operation_type_id ?? ''),
            'incoterm' => \App\Services\ExportInvoicePolicy::INCOTERMS[$document->invoice->operation_type_id ?? ''] ?? null,
            'total_igv' => $document->total_igv,
            'total' => $document->total,
                'total_payable' => $document->total_payable,
                'settlement_adjustment' => $document->settlement_adjustment,
                'calculation_snapshot' => $document->calculation_snapshot,
            'total_paid' => $total_payment,
            'balance' => $creditSettlement['receivable'] ?? \App\Support\Exact\Decimal::represent($balance),
            'credit_settlement' => $creditSettlement,
            'has_open_balance' => $balance->isPositive(),
            'has_pdf' => true,
            'btn_voided' => false,
            'items' => self::mapDocumentItems($document),
            'payments' => $document->payments->map(function ($row) {
                return [
                    'id' => $row->id,
                    'date_of_payment' => $row->date_of_payment->format('d/m/Y'),
                    'payment_method_type_description' => \App\Services\Payments\ReceiptPresentation::method($row),
                    'destination_description' => \App\Services\Payments\ReceiptPresentation::destination($row),
                    'reference' => $row->reference,
                    'payment' => $row->payment,
                ];
            })->values(),
        ];
        return $data;
    }

    /**
     * Resuelve las filas de ítems del comprobante (relación, consulta directa o tabla document_items).
     */
    protected static function resolveDocumentItemRows(Document $document)
    {
        if ($document->relationLoaded('items') && $document->items->isNotEmpty()) {
            return $document->items;
        }

        $items = $document->items()->get();
        if ($items->isNotEmpty()) {
            return $items;
        }

        return DocumentItem::query()
            ->where('document_id', $document->id)
            ->get();
    }

    public static function mapDocumentItems(Document $document): array
    {
        $rows = self::resolveDocumentItemRows($document);

        if ($rows->isEmpty()) {
            return [];
        }

        return QuotationResource::getTransformItems($rows, $document->currency_type_id)
            ->map(function ($row) {
                $item = $row['item'] ?? null;
                if (is_object($item)) {
                    $item = json_decode(json_encode($item), true);
                }

                $description = data_get($item, 'description')
                    ?: data_get($item, 'name')
                    ?: data_get($item, 'full_description')
                    ?: ($row['name_product_pdf'] ?? null);

                if (is_array($description)) {
                    $description = implode(' | ', array_filter($description));
                }

                if (isset($item['lots']) && is_array($item['lots'])) {
                    foreach ($item['lots'] as &$serial) {
                        if (isset($serial['id'])) $serial['id'] = IntegerTransport::value($serial['id']);
                    }
                    unset($serial);
                }

                $row['item'] = $item;
                $row['id'] = IntegerTransport::value($row['id']);
                $row['description'] = $description;
                $row['quantity'] = (string) ($row['quantity'] ?? '0');
                $row['unit_price'] = (string) ($row['unit_price'] ?? '0');
                $row['total'] = (string) ($row['total'] ?? '0');

                return $row;
            })
            ->values()
            ->all();
    }
}
// ######## FIN MODALIDAD DE EMISIÓN FISCAL ########
