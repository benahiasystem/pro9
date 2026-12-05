<?php

namespace App\Http\Resources\Tenant;

use App\Models\Tenant\EmailSendLog;
use App\Models\Tenant\SaleNote;
use App\Services\Fiscal\DocumentEditPolicy;
// ######## INICIO MIGRACIÓN MONEDA VENEZUELA ########
use App\Support\Venezuela\Localization;
// ######## FIN MIGRACIÓN MONEDA VENEZUELA ########
use Illuminate\Http\Resources\Json\ResourceCollection;

class DocumentCollection extends ResourceCollection
{
    /**
     * Transform the resource collection into an array.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return mixed
     */
    public function toArray($request)
    {
        // ResourceCollection may wrap models in DocumentResource and convert to a base Collection.
        $this->collection = new \Illuminate\Database\Eloquent\Collection($this->collection->map(
            fn ($row) => $row instanceof \Illuminate\Http\Resources\Json\JsonResource ? $row->resource : $row
        )->all());
        // ########## INICIO CAMBIO POSTGRESQL 17
        if ($this->collection->isNotEmpty() && $this->collection->first()->getConnection()->getDriverName()==='pgsql') {
            return \App\Support\Exact\ReadBalanceScope::run($this->collection,fn ()=>$this->renderRows($request));
        }
        return $this->renderRows($request);
    }

    private function renderRows($request)
    {
        // ######### FIN CAMBIO POSTGRESQL 17
        $this->collection->loadMissing('emission');
        $this->collection->filter(fn ($row) => $row->document_type_id === '01')
            ->loadMissing(['affected_documents.document', 'reference_guides', 'dispatch']);
        \App\Services\Fiscal\HkaCreditInvoice::preload($this->collection);
        if (\App\Services\Fiscal\IslrRetentionService::available()) $this->collection->loadMissing(['received_retentions.islr_operations']);
        if (\App\Services\Fiscal\IvaRetentionService::available()) $this->collection->loadMissing(['fiscal_data','received_retentions.operations']);
        \App\Services\Fiscal\FiscalIdentity::preload($this->collection);
        $mailLogs=$this->collection->isEmpty() ? collect() : EmailSendLog::Document()->whereIn('relation_id',$this->collection->modelKeys())->get()->groupBy('relation_id');
        $saleNotes = $this->collection->isEmpty() ? collect() : SaleNote::query()
            ->whereIn('document_id', $this->collection->modelKeys())
            ->orWhereIn('id', $this->collection->pluck('sale_note_id')->filter()->unique()->values())
            ->get();
        $saleNotesByDocument = $saleNotes->groupBy('document_id');
        $saleNotesById = $saleNotes->keyBy('id');
        $formattedSaleNotes = [];

        return $this->collection->map(function ($row) use ($request, $mailLogs, $saleNotesByDocument, $saleNotesById, &$formattedSaleNotes) {
            $hasRegisteredNotes = $row->document_type_id === '01'
                && $row->affected_documents->contains(fn ($note) => $note->creation_key !== null);
            $edit = DocumentEditPolicy::view($row, $hasRegisteredNotes);
            $has_pdf = true;
            $btn_note = false;
            $btn_guide = true; // Boton para generar orden de entrega
            $btn_delete_doc_type_03 = false;

            $affected_document = null;

            if ($row->group_id === '01') {
                if ($row->state_type_id === '05') {
                    $btn_note = true;
                }

                if (in_array($row->document_type_id, ['07', '08'])) {
                    $btn_note = false;
                }
            }

            if ($row->group_id === '02') {
                if ($row->state_type_id === '05') {
                    $btn_note = true;
                    // envio individual

                }

                if (in_array($row->document_type_id, ['07', '08'])) {
                    $btn_note = false;
                }

            }

            $btn_guide = $btn_note;
            $btn_note=$row->document_type_id === '01' && \App\Services\Fiscal\FiscalNote::reason($row) === null;
            if ($btn_guide === false && ($row->state_type_id === '01')) {
                // #750
                $btn_guide = true;
            }

            // $btn_recreate_document = config('tenant.recreate_document');
            $btn_recreate_document = auth()->user()->recreate_documents;

            $btn_change_to_registered_status = false;
            if ($row->state_type_id === '01') {
                $btn_change_to_registered_status = config('tenant.change_to_registered_status');
            }

            $total_payment = \App\Support\Exact\Decimal::represent(\App\Support\Exact\Decimal::sum($row->payments->map(fn ($payment) => $payment->exactValue('payment'))));

            $balance = $row->exactBalance();
            $creditSettlement = \App\Services\Fiscal\NoteRefund::invoiceSummary($row, $balance);

            $linkedNotes = $saleNotesByDocument->get($row->id, collect());
            $sourceNote = $saleNotesById->get($row->sale_note_id);
            if ($sourceNote && !$linkedNotes->contains('id', $sourceNote->id)) {
                $linkedNotes = $linkedNotes->concat([$sourceNote]);
            }
            $nvs = $linkedNotes->sortBy('id', SORT_REGULAR)->values()->map(function (SaleNote $note) use (&$formattedSaleNotes) {
                return $formattedSaleNotes[$note->id] ??= $note->getCollectionData();
            });

            $order_note = $row->getOrderNoteCollection();
            // Regresa si se hn enviado correos
            $email_send_it = false;
            $email_send_it_array = [];
            $send_it = $mailLogs->get($row->id,collect());
            if (count($send_it) > 0) {
                /** @var EmailSendLog $log*/
                foreach ($send_it as $log) {
                    $email_send_it_array[] = [
                        'email' => $log->email,
                        'send_it' => $log->sendit,
                        'send_date' => $log->created_at->format('Y-m-d H:i'),
                    ];
                    if ($email_send_it == false) {
                        $email_send_it = $log->sendit;
                    }
                }
            }
            $date_pay = $row->payments;
            $payment = '';
            if (count($date_pay) > 0) {
                foreach ($date_pay as $pay) {
                    $payment = $pay->date_of_payment->format('Y-m-d');
                }
            }

            $btn_retention = $row->document_type_id === '01';
            $custom_fields_data = $row->custom_fields_data;

            return [
                'id' => $row->id,
                'group_id' => $row->group_id,
                'fiscal_environment' => $row->fiscal_environment,
                'fiscal_environment_description' => $row->fiscal_environment_type->description,
                'date_of_issue' => $row->date_of_issue->format('d-m-Y'),
                'date_of_due' => (in_array($row->document_type_id, ['01'])) ? $row->invoice->date_of_due->format('d-m-Y') : null,
                'number' => $row->number_full,
                'fiscal_identity' => $row->fiscal_identity,
                'can_register_free_form_control' => \App\Services\Fiscal\FreeFormControl::canRegister($row,auth()->user()),
                'iva_retention' => \App\Services\Fiscal\IvaRetentionService::view($row),
                'islr_retention' => \App\Services\Fiscal\IslrRetentionService::view($row),
                    'fiscal_emission' => \App\Services\Fiscal\DocumentEmissionView::forDocument($row),
                'pdf_downloads' => \App\Services\Fiscal\HkaPdf::view($row, $request->is('api/*')),
                'customer_name' => $row->customer->name,
                'customer_number' => format_person_identity_document($row->customer),
                'customer_identity_document_type_description' => ($row->customer->identity_document_type_id ?? '') === 'ND' ? $row->customer->external_identity_type : optional(optional($row->customer)->identity_document_type)->description,
                'customer_telephone' => $row->customer->telephone,
                'customer_email' => optional($row->customer)->email,
                'custom_fields_data' => $custom_fields_data,
                'currency_type_id' => $row->currency_type_id,
                // ######## INICIO MIGRACIÓN MONEDA VENEZUELA ########
                'currency_type_symbol' => optional($row->currency_type)->symbol
                    ?: Localization::currencySymbol($row->currency_type_id),
                // ######## FIN MIGRACIÓN MONEDA VENEZUELA ########
                'exchange_rate_sale' => $row->exchange_rate_sale,
                'total_exportation' => $row->total_exportation,
                'exportation' => \App\Services\ExportInvoicePolicy::isExport($row->invoice->operation_type_id ?? ''),
                ...\App\Services\ThirdPartyInvoicePolicy::view($row),
                ...\App\Services\SpecialTaxRegimePolicy::view($row),
                'incoterm' => \App\Services\ExportInvoicePolicy::INCOTERMS[$row->invoice->operation_type_id ?? ''] ?? null,
                'total_exonerated' => $row->total_exonerated,
                'total_taxed' => $row->total_taxed,
                'total_igv' => $row->total_igv,
                'total' => $row->total,
                'total_payable' => $row->total_payable,
                'settlement_adjustment' => $row->settlement_adjustment,
                'calculation_snapshot' => $row->calculation_snapshot,
                'state_type_id' => $row->state_type_id,
                'state_type_description' => $row->state_type->description,
                'document_type_description' => $row->document_type->description,
                'document_type_id' => $row->document_type->id,
                'has_pdf' => $has_pdf,
                'download_pdf' => $row->download_external_pdf,
                'btn_voided' => false,
                'btn_note' => $btn_note,
                'btn_note_operations' => \App\Services\Fiscal\FiscalNote::ordinary($row) && $row->document_type_id === '07',
                'btn_guide' => $btn_guide,
                //                'btn_ticket' => $btn_ticket,
                'btn_recreate_document' => $btn_recreate_document,
                'btn_change_to_registered_status' => $btn_change_to_registered_status,
                'btn_delete_doc_type_03' => $btn_delete_doc_type_03,
                //                'voided' => $voided,
                'affected_document' => $affected_document,
                'created_at' => $row->created_at->format('Y-m-d H:i:s'),
                'updated_at' => $row->updated_at->format('Y-m-d H:i:s'),
                'user_name' => ($row->user) ? $row->user->name : '',
                'user_email' => ($row->user) ? $row->user->email : '',
                'user_id' => $row->user_id,
                'source_module' => $row->source_module,
                'source_module_description' => $this->getSourceModuleDescription($row->source_module),
                'email_send_it' => $email_send_it,
                'email_send_it_array' => $email_send_it_array,
                'external_id' => $row->external_id,

                'notes' => (in_array($row->document_type_id, ['01'])) ? $row->affected_documents->map(function ($row) {
                    return [
                        'id' => $row->id,
                        'document_id' => $row->document_id,
                        'note_credit_type_id' => $row->note_credit_type_id,
                        'note_type_description' => ($row->note_type == 'credit') ? 'NC' : 'ND',
                        'description' => $row->document->number_full,
                    ];
                }) : null,
                'sales_note' => $nvs,
                'order_note' => $order_note,
                'balance' => $creditSettlement['receivable'] ?? \App\Support\Exact\Decimal::represent($balance),
                'credit_settlement' => $creditSettlement,
                'has_open_balance' => $balance->isPositive(),
                'guides' => !empty($row->guides) ? (array) $row->guides : null,
                'purchase_order' => $row->purchase_order,
                'is_editable' => $edit['can_edit'],
                'can_edit' => $edit['can_edit'],
                'edit_block_reason' => $edit['edit_block_reason'],
                'dispatches' => $this->getDispatches($row),
                'fiscal_environment_type' => $row->fiscal_environment_type,
                'plate_numbers' => $row->getPlateNumbers(),
                'total_charge' => $row->total_charge,
                'filename' => $row->filename,
                'date_of_payment' => $payment,
                'btn_retention' => $btn_retention
            ];
        });
    }


    private function getSourceModuleDescription($source_module)
    {
        $labels = [
            'WEB' => 'Panel web',
            'MOZO' => 'Mozo',
            'VENDEYA' => 'Vendeya',
            'APP' => 'App móvil',
            'HOTEL' => 'Hotel',
            'POS' => 'POS',
        ];

        if (empty($source_module)) {
            return '—';
        }

        return $labels[$source_module] ?? $source_module;
    }

    private function getDispatches($row)
    {

        $dispatches = [];

        if (in_array($row->document_type_id, ['01'])) {

            $dispatches = $row->reference_guides->toBase();

            if ($row->dispatch) {
                $dispatches->push($row->dispatch);
            }

            $dispatches = $dispatches->unique('id')->values()->map(function ($dispatch) {
                return [
                    'description' => $dispatch->number_full,
                ];
            });

        }

        return $dispatches;

    }

}
