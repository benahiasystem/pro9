<?php

namespace App\CoreFacturalo;

use App\Database\IntegerTransport;
use App\CoreFacturalo\Requests\Inputs\Common\EstablishmentInput;
use App\Http\Controllers\Tenant\EmailController;
use App\Models\Tenant\DispatchItem;
use App\Services\SalesDocumentTypePolicy;
use App\Services\SalesCustomerIdentityPolicy;
use App\Services\LocalFiscalDocumentPolicy;
use Exception;
use App\Support\Pdf\Mpdf;
use Mpdf\HTMLParserMode;
use App\Traits\KardexTrait;
use App\Models\Tenant\Voided;
use App\Models\Tenant\Company;
use App\Models\Tenant\Establishment;
use Mpdf\Config\FontVariables;
use App\Models\Tenant\Dispatch;
use App\Models\Tenant\Document;
use App\Models\Tenant\PaymentMethodType;
use App\Models\Tenant\Retention;
use Mpdf\Config\ConfigVariables;
use App\Mail\Tenant\DocumentEmail;
use App\Models\Tenant\Configuration;
use Modules\Finance\Traits\FinanceTrait;
use App\CoreFacturalo\Helpers\QrCode\QrCodeGenerate;
use App\CoreFacturalo\Helpers\Storage\StorageDocument;
use Modules\Inventory\Models\Warehouse;
use App\CoreFacturalo\Requests\Inputs\Functions;
use App\Models\Tenant\PurchaseSettlement;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Modules\Finance\Traits\FilePaymentTrait;


/**
 * Class Facturalo
 *
 * @package App\CoreFacturalo
 */
class Facturalo
{
    // ######## INICIO VERIFICACION FINAL DE CALCULOS ########
    private bool $checkingCalculation = false;
    private array $deferredPaymentFiles = [];
    // ######## FIN VERIFICACION FINAL DE CALCULOS ########

    private bool $webDocuments = false;

    public function forWebDocuments(): self
    {
        $this->webDocuments = true;
        return $this;
    }
    use StorageDocument, FinanceTrait, KardexTrait, FilePaymentTrait;

    const REGISTERED = '01';
    const SENT = '03';
    const ACCEPTED = '05';
    const OBSERVED = '07';
    const REJECTED = '09';
    const CANCELING = '13';
    const VOIDED = '11';

    protected $configuration;
    protected $company;
    protected $document;
    protected $type;
    protected $actions;
    protected $response;
    protected $apply_change;

    public function __construct()
    {
        // ######## INICIO MODALIDAD DE EMISIÓN FISCAL ########
        $this->configuration = Configuration::first();
        $this->company = Company::active();
        $this->actions = [];
        $this->response = LocalFiscalDocumentPolicy::registeredResponse();
        // ######## FIN MODALIDAD DE EMISIÓN FISCAL ########
    }

    public function setDocument($document)
    {
        $this->document = $document;
    }

    public function getDocument()
    {
        return $this->document;
    }

    public function getActions()
    {
        return $this->actions;
    }

    public function setType($type)
    {
        $this->type = $type;
    }

    public function getResponse()
    {
        return $this->response;
    }

    // ######## INICIO PERSISTENCIA FISCAL VENEZUELA ########
    public function save($inputs)
    {
        return \App\Database\SqlErrors::transaction(\Illuminate\Support\Facades\DB::connection('tenant'), fn () => $this->saveWithinTransaction($inputs));
    }
    // ######## FIN PERSISTENCIA FISCAL VENEZUELA ########
    private function saveWithinTransaction($inputs)
    {
        // ######## INICIO VERIFICACION FINAL DE CALCULOS ########
        $this->checkingCalculation = isset($inputs['expected_calculation']);
        $this->deferredPaymentFiles = [];
        if ($this->checkingCalculation || !empty($inputs['sale_note_id']) || !empty($inputs['sale_notes_relateds'])) {
            \App\Models\Tenant\Company::query()->lockForUpdate()->firstOrFail();
        }
        // ######## FIN VERIFICACION FINAL DE CALCULOS ########
        $this->actions = array_key_exists('actions', $inputs)?$inputs['actions']:[];
        $this->type = $inputs['type'];
        // ######## INICIO MONEDA DOCUMENTAL DE VENTAS ########
        if (in_array($this->type, ['invoice', 'credit', 'debit'], true)) {
            \App\Services\SalesDocumentCurrency::validate($inputs['currency_type_id'] ?? null);
        }
        // ######## FIN MONEDA DOCUMENTAL DE VENTAS ########
        if ($this->type === 'invoice') {
            $inputs['establishment_id'] = EstablishmentInput::validatedId($inputs['establishment_id'] ?? null);
            $inputs = \App\Services\Fiscal\PrepaymentReference::prepare($inputs);
        }
        // Acquire the serialization lock before any consistent read creates a transaction snapshot.
        if (in_array($this->type,['credit','debit'],true)) \App\Models\Tenant\Company::query()->lockForUpdate()->firstOrFail();
        if (!in_array($this->type, ['invoice', 'credit', 'debit'], true)) {
            \App\Services\ThirdPartyInvoicePolicy::assertInput($inputs);
        }

        // ########## INICIO CAMBIO SOLO FACTURAS Y NOTAS DE VENTA
        if ($this->type === 'invoice') {
            SalesDocumentTypePolicy::assertNewFiscalDocumentAllowed($inputs['document_type_id'] ?? null);
        }
        // ######### FIN CAMBIO SOLO FACTURAS Y NOTAS DE VENTA

        // ######## INICIO POLITICA IDENTIDAD ACTIVA EN VENTAS ########
        if (in_array($this->type, ['invoice', 'credit', 'debit'], true)) {
            \App\Services\ExportInvoicePolicy::assertInput($inputs, $this->webDocuments);
            $inputs = \App\Services\ThirdPartyInvoicePolicy::resolveInput($inputs, $this->webDocuments);
            SalesCustomerIdentityPolicy::assertCustomerAllowed($inputs['customer_id'] ?? null, \App\Services\ExportInvoicePolicy::isExport(\App\Services\ExportInvoicePolicy::operation($inputs)));
            if (($inputs['total_other_taxes'] ?? 0) > 0 && empty($inputs['taxes'])) \App\Services\Fiscal\FiscalAmounts::error('taxes','Los impuestos adicionales requieren un detalle identificable.');
        }
        // ######## FIN POLITICA IDENTIDAD ACTIVA EN VENTAS ########

        if (in_array($this->type, ['credit','debit'], true)) {
            if (empty($inputs['note_creation_key'])) \App\Services\Fiscal\FiscalAmounts::error('note_creation_key','Las notas requieren un UUID de creación y una factura original registrada.');
            \App\Models\Tenant\Company::query()->lockForUpdate()->firstOrFail();
            if ($existing = \App\Services\Fiscal\FiscalNote::existing($inputs)) { $this->document=$existing; return $this; }
            $inputs=\App\Services\Fiscal\FiscalNote::resolve($inputs);
        }
        switch ($this->type) {
            case 'debit':
            case 'credit':
                $document = Document::create($inputs);
                $document->note()->create($inputs['note']);
                if (!empty($inputs['note_creation_key'])) {
                    $document->forceFill(['customer'=>$inputs['customer'],'establishment'=>$inputs['establishment']])->save();
                }
                foreach ($inputs['items'] as $row) {
                    $document->items()->create(!empty($inputs['note_creation_key']) ? $row : (in_array($this->type, ['invoice','credit','debit'], true) ? \App\Services\Fiscal\FiscalDocumentPersistence::line($row + ['currency_type_id'=>$document->currency_type_id, 'exchange_rate_sale'=>$document->exchange_rate_sale], \App\Services\ExportInvoicePolicy::isExport(\App\Services\ExportInvoicePolicy::operation($inputs))) : $row));
                }
                if($this->type === 'credit') $this->saveFee($document, $inputs['fee']);
                // ######## INICIO PERSISTENCIA FISCAL VENEZUELA ########
                \App\Services\Fiscal\FiscalDocumentPersistence::fiscalData($document, $inputs['fiscal_data'] ?? []);
                \App\Services\Fiscal\FiscalDocumentPersistence::otherTaxes($document, $inputs['taxes'] ?? []);
                \App\Services\Fiscal\FiscalDocumentPersistence::summarize($document);
                \App\Services\Fiscal\FiscalDocumentPersistence::applySettlements($document, $inputs);
                if ($this->type === 'debit') $this->savePayments($document, $inputs['payments'] ?? []);
                \App\Services\Fiscal\FiscalNote::finish($document);
                // ######## FIN PERSISTENCIA FISCAL VENEZUELA ########
                $this->document = Document::find($document->id);
                break;
            case 'invoice':
                // ######## INICIO CLASIFICACION DE COBROS Y CAJA ########
                $sourceNotes = \App\Services\Payments\SaleNoteReceiptsRequired::lockOwners($inputs);
                $inputs = \App\Services\Fiscal\InvoiceSourcePrices::resolveOrder($inputs, $sourceNotes);
                \App\Services\Payments\QuotationReceiptsRequired::assertPresent($inputs['quotation_id'] ?? null, $inputs['payments'] ?? []);
                \App\Services\Payments\SaleNoteReceiptsRequired::assertPresent($sourceNotes, $inputs['payments'] ?? []);
                \App\Services\Payments\TechnicalServiceReceiptsRequired::assertPresent($inputs['technical_service_id'] ?? null, $inputs['payments'] ?? []);
                // ######## FIN CLASIFICACION DE COBROS Y CAJA ########
                $inputs=\App\Services\Fiscal\OrderInvoiceInventory::prepare($inputs,false,null,count($sourceNotes)===1 ? (int)$sourceNotes[0] : null);
                $inputs=\App\Services\Fiscal\DeliveryOrderInvoiceInventory::prepare($inputs);
                $inputs=\App\Services\Fiscal\SaleNoteInvoiceInventory::prepare($inputs,$sourceNotes);
                // ######## INICIO MONEDA DOCUMENTAL DE VENTAS ########
                // ######## INICIO TASAS COMERCIALES ########
                $rates = app(\App\Services\ExchangeRates\SalesExchangeRateService::class);
                $isConversion = $sourceNotes || !empty($inputs['quotation_id']) || !empty($inputs['technical_service_id'])
                    || !empty($inputs['order_note_id']) || !empty($inputs['_validated_dispatch_ids']);
                $salesClaim = $isConversion ? null : $rates->apply($inputs, $this->webDocuments);
                // ######## FIN TASAS COMERCIALES ########
                [$inputs, $sourcePrices] = \App\Services\Fiscal\InvoiceSourcePrices::prepare($inputs, $sourceNotes);
                if ($sourcePrices && !hash_equals($sourcePrices['confirmation'], (string) ($inputs['source_price_confirmation'] ?? ''))) {
                    \App\Services\Fiscal\FiscalAmounts::error('source_price_confirmation', 'Consulte y confirme el nuevo total en bolívares antes de facturar.');
                }
                // ######## FIN MONEDA DOCUMENTAL DE VENTAS ########
                $document = Document::create($inputs);
                // ######## INICIO CLASIFICACION DE COBROS Y CAJA ########
                $rates->link($document, $salesClaim);
                \App\Services\Payments\SaleNoteReceiptsRequired::attach($sourceNotes, $document->id);
                // ######## FIN CLASIFICACION DE COBROS Y CAJA ########
                $document->invoice()->create($inputs['invoice']);
                $modifiers = \App\Services\Fiscal\InvoiceModifiers::byLine($document, $inputs['items']);
                foreach ($inputs['items'] as $index => $row) {
                    $row['_invoice_modifier_components'] = $modifiers[$index] ?? [];
//                    $purchase_unit_price = $row['purchase_unit_price'];
//                    $row['item']['purchase_unit_price'] = $purchase_unit_price;
                    $saleNoteComponents = $row['_sale_note_components'] ?? null;
                    $saleNoteIsSet = $saleNoteComponents === null ? null : ($row['_sale_note_is_set'] ?? true);
                    unset($row['_sale_note_components'], $row['_sale_note_is_set']);
                    $prepared = \App\Services\Fiscal\FiscalDocumentPersistence::line(
                        $row + ['currency_type_id' => $document->currency_type_id, 'exchange_rate_sale' => $document->exchange_rate_sale],
                        \App\Services\ExportInvoicePolicy::isExport(\App\Services\ExportInvoicePolicy::operation($inputs)),
                        $row['_order_components'] ?? $saleNoteComponents,
                        $saleNoteIsSet
                    );
                    if (isset($row['_order_legacy_inventory'])) $prepared['item']['legacy_order_note_inventory']=$row['_order_legacy_inventory'];
                    $document->items()->create($prepared);
                    // $row['document_id']=  $document->id;
                    // $item = new DocumentItem($row);
                    // $item->push();
                }
                \App\Services\Fiscal\FiscalDocumentPersistence::otherTaxes($document, $inputs['taxes'] ?? []);
                \App\Services\Fiscal\FiscalDocumentPersistence::summarize($document);
                // ######## INICIO MONEDA DOCUMENTAL DE VENTAS ########
                if ($sourcePrices && !$document->exactValue('total')->isEqualTo(\App\Support\Exact\Decimal::of($sourcePrices['exact_total']))) {
                    \App\Services\Fiscal\FiscalAmounts::error('total', 'El total calculado difiere de la vista previa. Actualice la factura.');
                }
                // ######## FIN MONEDA DOCUMENTAL DE VENTAS ########
                $this->savePayments($document, $inputs['payments']);
                $this->updatePrepaymentDocuments($inputs, $document);
                if($inputs['hotel']) $document->hotel()->create($inputs['hotel']);
                if($inputs['transport']) $document->transport()->create($inputs['transport']);
                // ######## INICIO PERSISTENCIA FISCAL VENEZUELA ########
                \App\Services\Fiscal\FiscalDocumentPersistence::fiscalData($document, $inputs['fiscal_data'] ?? []);
                \App\Services\Fiscal\FiscalDocumentPersistence::otherTaxes($document, $inputs['taxes'] ?? []);
                \App\Services\Fiscal\FiscalDocumentPersistence::summarize($document);
                \App\Services\Fiscal\FiscalDocumentPersistence::applySettlements($document, $inputs);
                // ######## INICIO CLASIFICACION DE COBROS Y CAJA ########
                \App\Services\Fiscal\PrepaymentBalance::initializeNew($document);
                $outstanding = \App\Support\Exact\Receivables::balancesForDocuments([$document])[$document->id];
                \App\Support\Exact\Installments::save($document, array_values($inputs['fee'] ?? []), \App\Support\Exact\Decimal::max(0, $outstanding));
                // ######## FIN CLASIFICACION DE COBROS Y CAJA ########
                // ######## FIN PERSISTENCIA FISCAL VENEZUELA ########
                \App\Services\Payments\CalculationExpectation::verify($document,$inputs);
                if (\App\Services\Fiscal\SaleNoteConversionIgtf::collect($document, $sourceNotes, $inputs['sale_note_igtf_confirmation'] ?? null)) {
                    $outstanding = $document->exactBalance(true);
                }
                \App\Services\Fiscal\FiscalDocumentPersistence::assertFreeFormCashCollection($document,$outstanding);
                foreach ($this->deferredPaymentFiles as [$fileInput,$receipt]) $this->saveFilesFromPayments($fileInput,$receipt,'documents');
                $this->deferredPaymentFiles = [];
                \App\Services\Fiscal\HkaDispatchRelations::attach($document,$inputs);
                \App\Services\Fiscal\HkaCreditInvoice::captureCreation($document, $this->webDocuments);
                $this->document = Document::find($document->id);
                break;
            case 'voided':
                \App\Services\Fiscal\LegacyVoidedOperation::reject();
                break;
            case 'retention':
                $document = Retention::create($inputs);
                foreach ($inputs['documents'] as $row) {
                    $document->documents()->create($row);
                }
                $this->document = Retention::find($document->id);
                break;
            case 'purchase_settlement':
                \App\Services\Fiscal\PurchaseSettlementPolicy::assertAvailable($inputs['document_type_id'] ?? null);
                $inputs = \App\Services\Fiscal\PurchaseSettlementAdvances::normalize($inputs);
                if (empty($inputs['items'])) \App\Services\Fiscal\FiscalAmounts::error('items', 'Agregue al menos una partida.');
                $document = PurchaseSettlement::create($inputs);
                \App\Support\Exact\CommercialCalculation::defer($document, function () use ($document, $inputs) {
                    foreach ($inputs['items'] as $row) $document->items()->create($row);
                });
                $this->document = PurchaseSettlement::find($document->id);
                break;
            default:
                if (!empty($inputs['creation_key'])) {
                    $this->document=\App\Services\Fiscal\DeliveryOrderPersistence::save($inputs);
                    break;
                }
                if (!empty($inputs['id'])) {
                    $editing=\App\Services\Fiscal\DeliveryOrderInput::order($inputs['id']);\App\Services\Fiscal\DeliveryOrderPersistence::assertEditable($editing);
                }
                DispatchItem::query()->where('dispatch_id', $inputs['id'])->delete();
                $document = Dispatch::query()->updateOrCreate([
                    'id' => $inputs['id']
                ], $inputs);
                foreach ($inputs['items'] as $row) {
                    $document->items()->create(in_array($this->type, ['invoice','credit','debit'], true) ? \App\Services\Fiscal\FiscalDocumentPersistence::line($row + ['currency_type_id'=>$document->currency_type_id, 'exchange_rate_sale'=>$document->exchange_rate_sale], \App\Services\ExportInvoicePolicy::isExport(\App\Services\ExportInvoicePolicy::operation($inputs))) : $row);
                }
                $this->document = Dispatch::find($document->id);
                break;
        }
        // ######## INICIO EMISION HKA DEMO ########
        if ($this->document instanceof Document) {
            \App\Services\Fiscal\HkaDomesticInvoicePolicy::assertPaid($this->document);
            app(\App\Services\Fiscal\HkaMail::class)->registerAutomatic($this->document,
                (bool) optional($this->configuration)->auto_send_pdf_email || ($this->actions['send_email'] ?? false) === true);
        }
        if (($this->type === 'invoice' || \App\Services\Fiscal\FiscalNote::ordinary($this->document)) && $this->document->fiscal_emission_mode === 'digital'
            && $this->document->fiscal_environment === 'demo') {
            $id = $this->document->id;
            $database = $this->document->getConnection()->getDatabaseName();
            $this->document->getConnection()->afterCommit(function () use ($id, $database) {
                try {
                    if ((new Document)->getConnection()->getDatabaseName() !== $database) return;
                    $document = Document::findOrFail($id);
                    $this->response['fiscal_emission'] = app(\App\Services\Fiscal\HkaEmission::class)->sendAutomatic($document);
                    $this->response['sale_saved'] = true;
                    $this->response['message'] = 'Venta guardada. '.$this->response['fiscal_emission']['description'];
                    if (($this->response['fiscal_emission']['diagnostic'] ?? null) === \App\Services\Fiscal\HkaEmission::DEFERRED_MESSAGE) {
                        $this->response['message'] = \App\Services\Fiscal\HkaEmission::DEFERRED_MESSAGE;
                    }
                    $this->document = $document->fresh();
                } catch (\Throwable $exception) {
                    $this->response['sale_saved'] = true;
                    $this->response['message'] = 'Venta guardada. El resultado fiscal requiere consulta.';
                }
            });
        }
        // ######## FIN EMISION HKA DEMO ########
        return $this;
    }

    public function sendEmail()
    {
        // Digital invoices are sent once by HKA after their fiscal confirmation.
        if ($this->document instanceof Document && \App\Services\Fiscal\HkaMail::applies($this->document)) return;
        $send_email = ($this->actions['send_email'] === true) ? true : false;

        if($send_email){

            $company = $this->company;
            $document = $this->document;
            $email = ($this->document->customer) ? $this->document->customer->email : $this->document->supplier->email;
            $mailable =new DocumentEmail($company, $document);
            $id =  $document->id;
            $model = __FILE__.";;".__LINE__;
            $sendIt = EmailController::SendMail($email, $mailable, $id, $model);
            /*
            Configuration::setConfigSmtpMail();
            $array_email = explode(',', $email);
            if (count($array_email) > 1) {
                foreach ($array_email as $email_to) {
                    $email_to = trim($email_to);
                if(!empty($email_to)) {
                        Mail::to($email_to)->send(new DocumentEmail($company, $document));
                    }
                }
            } else {
                Mail::to($email)->send(new DocumentEmail($company, $document));
            }
            */

        }
    }

    public function updateState($state_type_id)
    {
        // ######## INICIO MODALIDAD DE EMISIÓN FISCAL ########
        $this->document->update(['state_type_id' => $state_type_id]);
        // ######## FIN MODALIDAD DE EMISIÓN FISCAL ########
    }

    private function renderMpdfSafely(callable $callback)
    {
        $previous = set_error_handler(function ($severity, $message, $file = '', $line = 0) use (&$previous) {
            if ($severity === E_WARNING && strpos($message, 'Trying to access array offset on') !== false) {
                return true;
            }

            return $previous ? ($previous)($severity, $message, $file, $line) : false;
        });

        try {
            return $callback();
        } finally {
            restore_error_handler();
        }
    }

    private function renderPdfBody(Mpdf $pdf, string $stylesheet, string $html, ?array $ticketConfig): Mpdf
    {
        $render = function (Mpdf $page) use ($stylesheet, $html) {
            $page->WriteHTML($stylesheet, HTMLParserMode::HEADER_CSS);
            $this->renderMpdfSafely(fn () => $page->WriteHTML($html, HTMLParserMode::HTML_BODY));
        };
        $render($pdf);
        if (!$ticketConfig || $this->type !== 'invoice' || (string) $this->document->document_type_id !== '01') {
            return $pdf;
        }

        return TicketPdf::fit($pdf, $ticketConfig, $render);
    }

    public function createPdf($document = null, $type = null, $format = null, $output = 'pdf', array $downloadOptions = []) {
        ini_set("pcre.backtrack_limit", "5000000");
        $format_pdf = $this->actions['format_pdf'] ?? 'a4';

        $this->document = ($document != null) ? $document : $this->document;
        $format_pdf = ($format != null) ? $format : $format_pdf;
        $this->type = ($type != null) ? $type : $this->type;

        // ######## INICIO PDF HKA PERSISTENTE ########
        if ($this->document instanceof Document && \App\Services\Fiscal\HkaPdf::applies($this->document)
            && in_array($format_pdf, ['a4', 'a5'], true) && $output === 'html') $format_pdf = 'ticket';
        if ($this->document instanceof Document && \App\Services\Fiscal\HkaPdf::applies($this->document)
            && in_array($format_pdf, ['a4', 'a5'], true)) {
            if ($this->document->getConnection()->transactionLevel()) {
                if ($output === 'string') throw \Illuminate\Validation\ValidationException::withMessages(['pdf' => 'El PDF HKA está pendiente de confirmación.']);
                return $this;
            }
            $service = app(\App\Services\Fiscal\HkaPdf::class);
            if ($output === 'string') return $service->download($this->document, $format_pdf);
            if ($format_pdf === 'a4') $service->storeConfirmed($this->document);
            else $service->download($this->document, $format_pdf);
            return $this;
        }
        // ######## FIN PDF HKA PERSISTENTE ########
        $template = new Template();
        $pdf = new Mpdf();

        // Usa el logo del establecimiento cuando no esté configurado el logo de la empresa, para que los PDFs de las facturas siempre muestren el logo de la sucursal.
        if (empty($this->company->logo) && $this->document && $this->document->establishment && !empty($this->document->establishment->logo)) {
            $this->company->logo = $this->document->establishment->logo;
        }

        $height_logo = HelperFacturalo::logo_heigth($this->document->establishment_id, $this->company);
        $heightQr = 95;
        if($this->document->document_type_id === '09') {
            if($this->document->qr_url) {
                $qrCode = new QrCodeGenerate();
                $this->document->qr = $qrCode->displayPNGBase64($this->document->qr_url);
                $heightQr = $qrCode->getHeightQr();
            }
        }


        $base_pdf_template = Establishment::find($this->document->establishment_id)->template_pdf;
        if (($format_pdf === 'ticket') OR
            ($format_pdf === 'ticket_58'))
        {
            $base_pdf_template = Establishment::find($this->document->establishment_id)->template_ticket_pdf;
        }

        $pdf_margin_top = 15;
        $pdf_margin_right = 15;
        $pdf_margin_bottom = 15;
        $pdf_margin_left = 15;

        if (in_array($base_pdf_template, ['full_height', 'default3_new','rounded'])) {
            $pdf_margin_top = 5;
            $pdf_margin_right = 5;
            $pdf_margin_bottom = 5;
            $pdf_margin_left = 5;
        }
        if ($base_pdf_template === 'blank' && in_array($this->document->document_type_id, ['09'])) {
            $pdf_margin_top = 15;
            $pdf_margin_right = 5;
            $pdf_margin_bottom = 15;
            $pdf_margin_left = 14;
        }
        if (substr($base_pdf_template, 0, 7) === 'facnova') {
            $pdf_margin_top = 10;
            $pdf_margin_right = 4;
            $pdf_margin_bottom = 5;
            $pdf_margin_left = 15;
        }

        $optional_configuration = [
            'enabled_price_items_dispatch' => $this->configuration->enabled_price_items_dispatch,
            'is_preview' => false,
        ];
        // Only the dedicated 80MM download supplies this option; previews and printing do not.
        if ($format_pdf === 'ticket' && $output === 'string' && !empty($downloadOptions['hka_ticket_qr'])) {
            $optional_configuration['hka_ticket_qr'] = $downloadOptions['hka_ticket_qr'];
            $heightQr += 42;
        }

        $html = $template->pdf($base_pdf_template, $this->type, $this->company, $this->document, $format_pdf, $optional_configuration);

        if (($format_pdf === 'ticket') OR
            ($format_pdf === 'ticket_58'))
        {
            $base_pdf_template = Establishment::find($this->document->establishment_id)->template_ticket_pdf;

            $width = ($format_pdf === 'ticket_58') ? 56 : 72 ;
            if ($format_pdf === 'ticket' || (string) $this->document->document_type_id !== '01') {
                if(config('tenant.enabled_template_ticket_80')) $width = 76;
                if(config('tenant.enabled_template_ticket_70')) $width = 70;
            }

            $company_name      = (strlen($this->company->name) / 20) * 10;
            $company_address   = (strlen($this->document->establishment->address) / 30) * 10;
            $company_number    = $this->document->establishment->telephone != '' ? '10' : '0';
            $customer_name = 0;
            $customer_address = 0;
            $customer_department_id = 0;
            if($this->document->customer) {
                $customer_name     = strlen($this->document->customer->name) > '25' ? '10' : '0';
                $customer_address  = (strlen($this->document->customer->address ?? '') / 200) * 10;
                $customer_department_id  = ($this->document->customer->department_id == 16) ? 20:0;
            }
            $p_order           = $this->document->purchase_order != '' ? '10' : '0';

            $regime_height = \App\Services\SpecialTaxRegimePolicy::applies($this->document) ? 16 : 0;
            $third_party_height = 0;
            if ($this->document instanceof Document && \App\Services\ThirdPartyInvoicePolicy::isThirdParty($this->document)) {
                $third = (array) $this->document->fiscal_data->third_party;
                $characters_per_line = $format_pdf === 'ticket_58' ? 26 : 35;
                $third_party_height = 8 + 4 * (ceil(mb_strlen($third['name'] ?? '') / $characters_per_line)
                    + ceil(mb_strlen($third['address'] ?? '') / $characters_per_line) + 1);
                if ($this->document->taxes->where('tax_kind', 'IGTF')->sum('amount') > 0) $third_party_height += 6;
            }

            $total_prepayment = $this->document->total_prepayment != '' ? '10' : '0';
            $total_discount = $this->document->total_discount != '' ? '10' : '0';
            $was_deducted_prepayment = $this->document->was_deducted_prepayment ? '10' : '0';

            $total_exportation = $this->document->total_exportation != '' ? '10' : '0';
            $total_exonerated  = $this->document->total_exonerated != '' ? '10' : '0';
            $total_taxed       = $this->document->total_taxed != '' ? '10' : '0';

            $quantity_rows     = count($this->document->items) + $was_deducted_prepayment;
            $document_payments = $this->ticketPaymentRowCount($format_pdf);
            // Credit installments and the received/applied currency details add lines to tickets.
            $receipt_detail_height = $this->document instanceof Document ? $document_payments * 12 : 0;
            $installment_height = ($this->document instanceof Document || $this->document instanceof \App\Models\Tenant\SaleNote)
                ? count($this->document->fee ?? []) * 8 : 0;
            $document_transport     = ($this->document->transport) ? 30 : 0;
            $document_retention     = ($this->document instanceof Document && $this->document->retention_amount > 0) ? 10 : 0;

            $extra_by_item_additional_information = 0;
            $extra_by_item_description = 0;
            $discount_global = 0;
            foreach ($this->document->items as $it) {
                // ######## INICIO ALTURA DEL DISEÑO DE FACTURA 58 MM ########
                if ($this->type === 'invoice' && $format_pdf === 'ticket_58' && (string) $this->document->document_type_id === '01') {
                    $description = $it->name_product_pdf ?: $it->item->description;
                    $extra_by_item_description += 4 + 4 * max(0, (int) ceil(mb_strlen(strip_tags((string) $description)) / 28) - 1);
                }
                if ($this->type === 'invoice' && $format_pdf === 'ticket' && (string) $this->document->document_type_id === '01'
                    && in_array($base_pdf_template, ['marca_de_agua', 'Plantilla_personalizable'], true)) {
                    $description = $it->name_product_pdf ?: $it->item->description;
                    $extra_by_item_description += 4 + 4 * max(0, (int) ceil(mb_strlen(strip_tags((string) $description)) / 32) - 1);
                }
                // ######## FIN ALTURA DEL DISEÑO DE FACTURA 58 MM ########
                if(strlen($it->item->description)>100){
                    $extra_by_item_description +=24;
                }
                if ($this->type === 'invoice' && in_array($format_pdf, ['ticket','ticket_58'], true) && strlen(\App\Support\Exact\Decimal::represent(\App\Support\Exact\Decimal::read($it, 'quantity'))) > 7) {
                    $extra_by_item_description += 6;
                }
                if ($this->type === 'invoice' && $format_pdf === 'ticket' && in_array($base_pdf_template, ['default','modern-2027'], true)) {
                    $charsPerLine = $base_pdf_template === 'default' ? 32 : 22;
                    $extra_by_item_description += 4 * max(0, (int) ceil(mb_strlen(strip_tags((string) $it->item->description)) / $charsPerLine) - 1);
                }
                if ($it->discounts) {
                    $discount_global = $discount_global + 1;
                }
                if($it->additional_information){
                    $extra_by_item_additional_information += count($it->additional_information) * 5;
                }
            }
            $legends = $this->document->legends != '' ? '10' : '0';

            $quotation_id = ($this->document->quotation_id) ? 15:0;

            // Calcular el height sobre terminos y condiciones
            $terms_condition = preg_replace('/<\/[a-zA-Z0-9]+>/', "\n", $this->document->terms_condition ?? '');
            $terms_condition = preg_replace('/<[^\/][^>]*>/', '', $terms_condition);
            $terms_condition = html_entity_decode($terms_condition);
            $terms_condition = preg_replace("/[\r\n]+/", "\n", $terms_condition);
            $terms_condition = trim($terms_condition);
            $linesTerms = explode("\n", $terms_condition);
            $totalLinesTerms = 0;

            foreach ($linesTerms as $line) {
                $line = trim($line);
                if (strlen($line) > 0) {
                    $wrapped = ceil(strlen($line) / 35);
                    $totalLinesTerms += $wrapped;
                }
            }
            $height_terms = $totalLinesTerms * 2;
            $height_legend = 0;

            $append_height = 0;

            if($this->type === 'dispatch')
            {
                $append_height = 15;
                $this->appendHeightFromDispatch($append_height, $format, $this->document);
            }
            $heightQr = ($heightQr - 95);
            if ($format_pdf === 'ticket_58') $heightQr += 10; // evita una pagina en blanco cuando esta el qr

            $ticketConfig = [
                'mode' => 'utf-8',
                'format' => [
                    $width,
                    80 +
                    // ######## INICIO ALTURA DEL ENCABEZADO DE FACTURA ########
                    (($this->type === 'invoice' && (string) $this->document->document_type_id === '01')
                        ? ($format_pdf === 'ticket_58' ? 12 : 18) : 0) +
                    // ######## FIN ALTURA DEL ENCABEZADO DE FACTURA ########
                    // ######## INICIO ALTURA DEL DESGLOSE IGTF ########
                    (($this->type === 'invoice' && (string) $this->document->document_type_id === '01')
                        ? collect($this->document->taxes ?? [])->where('tax_kind', 'IGTF')->count() * 5 : 0) +
                    // ######## FIN ALTURA DEL DESGLOSE IGTF ########
                    $height_terms + (str_contains($html,'data-pdf-unit-price-rounding') ? 20 : 0) + (($format_pdf === 'ticket_58' && in_array($base_pdf_template, ['default'], true)) ? 6 : 0) + (($format_pdf === 'ticket' && in_array($base_pdf_template, ['default','modern-2027'], true) && $this->type === 'invoice') ? 5 : 0) +
                     $heightQr +
                     $height_logo +
                    (($quantity_rows * 8) + $extra_by_item_description) +
                    (($format_pdf === 'ticket_58' && $base_pdf_template === 'modern-2027')
                        ? \App\Support\Exact\PdfQuantities::extraHeight58($this->document->items) : 0) +
                    // ######## INICIO ESPACIO PARA LOTES EN NOTAS ########
                    (($this->document instanceof Document && in_array($this->document->document_type_id, ['07','08'], true))
                        ? \App\Support\Exact\PdfNoteLots::ticketExtraHeight($this->document->items) : 0) +
                    // ######## FIN ESPACIO PARA LOTES EN NOTAS ########
                    ($document_payments * 8) +
                    $receipt_detail_height + $installment_height +
                    ($discount_global * 8) +
                    $company_name +
                    $company_address +
                    $company_number +
                    $customer_name +
                    $customer_address +
                    $third_party_height + $regime_height + (count(\App\Services\Fiscal\SpecialTaxpayerPolicy::forPrint($this->document)) * 12) +
                    (($this->document instanceof Document && $this->document->relationLoaded('fiscal_data') && !empty($this->document->fiscal_data->iva_retention_prevision)) ? 16 : 0) +
                    (($this->document instanceof Document && $this->document->relationLoaded('fiscal_data') && !empty($this->document->fiscal_data->islr_retention_prevision)) ? 8 : 0) +
                    $p_order +
                    $legends +
                    $total_exportation +
                    $total_exonerated +

                    $total_taxed+
                    $total_prepayment +
                    $total_discount +
                    $was_deducted_prepayment +
                    $customer_department_id+
                    $quotation_id+
                    $extra_by_item_additional_information+
                    $height_legend+
                    $document_transport+
                    $append_height+
                    $document_retention
                ],
                'margin_top' => 0,
                'margin_right' => 1,
                'margin_bottom' => 0,
                'margin_left' => 1,
                'default_font' => 'monospace'
            ];
            $pdf = new Mpdf($ticketConfig);
        } elseif ($format_pdf === 'a5' && $this->type === 'invoice' && $this->document->document_type_id === '01'
            && in_array($base_pdf_template, ['default', 'modern-2027', 'marca_de_agua', 'Plantilla_personalizable'], true)) {
            $pdf = new Mpdf([
                'mode' => 'utf-8', 'format' => [210, 148],
                'margin_top' => 2, 'margin_right' => 5, 'margin_bottom' => 10, 'margin_left' => 5,
                'margin_footer' => 3, 'default_font' => 'arial', 'shrink_tables_to_fit' => 1,
            ]);
        }else if($format_pdf === 'a5'){

            $company_name      = (strlen($this->company->name) / 20) * 10;
            $company_address   = (strlen($this->document->establishment->address) / 30) * 10;
            $company_number    = $this->document->establishment->telephone != '' ? '10' : '0';
            $customer_name     = strlen($this->document->customer->name) > '25' ? '10' : '0';
            $customer_address  = (strlen($this->document->customer->address ?? '') / 200) * 10;
            $p_order           = $this->document->purchase_order != '' ? '10' : '0';

            $total_exportation = $this->document->total_exportation != '' ? '10' : '0';
            $total_exonerated  = $this->document->total_exonerated != '' ? '10' : '0';
            $total_taxed       = $this->document->total_taxed != '' ? '10' : '0';
            $quantity_rows     = count($this->document->items);

            $extra_by_item_description = 0;
            $discount_global = 0;
            foreach ($this->document->items as $it) {
                if(strlen($it->item->description)>100){
                    $extra_by_item_description +=24;
                }
                if ($it->discounts) {
                    $discount_global = $discount_global + 1;
                }
            }
            $legends = $this->document->legends != '' ? '10' : '0';


            $height = ($quantity_rows * 8) +
                    ($discount_global * 3) +
                    $company_name +
                    $company_address +
                    $company_number +
                    $customer_name +
                    $customer_address +
                    $p_order +
                    $legends +
                    $total_exportation +
                    $total_exonerated +
                    $total_taxed;
            $diferencia = 148 - (float)$height;

            $pdf = new Mpdf([
                'mode' => 'utf-8',
                'format' => [
                    210,
                    $diferencia + $height
                    ],
                'margin_top' => 2,
                'margin_right' => 5,
                'margin_bottom' => 20,
                'margin_left' => 5,
                'default_font' => 'arial'
            ]);


        } else {

            if ($base_pdf_template === 'brand') {
                $pdf_margin_top = 93.7;
                $pdf_margin_bottom = 74;
            }
            if ($base_pdf_template === 'blank' && in_array($this->document->document_type_id, ['09'])) {
                $pdf_margin_top = 110;
                $pdf_margin_bottom = 125;
            }

            $pdf_font_regular = config('tenant.pdf_name_regular');
            $pdf_font_bold = config('tenant.pdf_name_bold');

            $templateFontDir = app_path('CoreFacturalo'.DIRECTORY_SEPARATOR.'Templates'.
                                             DIRECTORY_SEPARATOR.'pdf'.
                                             DIRECTORY_SEPARATOR.$base_pdf_template.
                                             DIRECTORY_SEPARATOR.'font');

            $regularTtf = $pdf_font_regular
                ? $templateFontDir.DIRECTORY_SEPARATOR.$pdf_font_regular.'.ttf'
                : null;
            $boldTtf = $pdf_font_bold
                ? $templateFontDir.DIRECTORY_SEPARATOR.$pdf_font_bold.'.ttf'
                : null;

            $hasRegularFont = $regularTtf && file_exists($regularTtf);
            $hasBoldFont = $boldTtf && file_exists($boldTtf);

            if ($hasRegularFont) {
                $defaultConfig = (new ConfigVariables())->getDefaults();
                $fontDirs = $defaultConfig['fontDir'];

                $defaultFontConfig = (new FontVariables())->getDefaults();
                $fontData = $defaultFontConfig['fontdata'];

                $customFontData = [
                    'custom_regular' => [
                        'R' => $pdf_font_regular.'.ttf',
                    ],
                    'custom_bold' => [
                        'R' => ($hasBoldFont ? $pdf_font_bold : $pdf_font_regular).'.ttf',
                    ],
                ];

                $pdf = new Mpdf([
                    'fontDir' => array_merge($fontDirs, [$templateFontDir]),
                    'fontdata' => $fontData + $customFontData,
                    'margin_top' => $pdf_margin_top,
                    'margin_right' => $pdf_margin_right,
                    'margin_bottom' => $pdf_margin_bottom,
                    'margin_left' => $pdf_margin_left,
                    'default_font' => 'custom_regular'
                ]);

            } else {
                $pdf = new Mpdf([
                    'margin_top' => $pdf_margin_top,
                    'margin_right' => $pdf_margin_right,
                    'margin_bottom' => $pdf_margin_bottom,
                    'margin_left' => $pdf_margin_left,
                    'default_font' => 'arial'
                ]);
            }
        }

        $stylesheet = $template->pdfStylesheet($base_pdf_template, $this->type, $this->document, $format_pdf);


        // if (($format_pdf != 'ticket') AND ($format_pdf != 'ticket_58')) {
            // dd($base_pdf_template);// = config(['tenant.pdf_template'=> $configuration]);
        if(config('tenant.pdf_template_footer')) {
            $html_footer = '';
            if (($format_pdf != 'ticket') AND ($format_pdf != 'ticket_58')) {
                $html_footer = $template->pdfFooter($base_pdf_template, $this->document);
                $html_footer_legend = "";

                // if(isset($this->configuration->pdf_footer_images)) {
                //     $footer_images = is_string($this->configuration->pdf_footer_images)
                //         ? json_decode($this->configuration->pdf_footer_images, true)
                //         : $this->configuration->pdf_footer_images;

                //     if(is_object($footer_images)) {
                //         $footer_images = json_decode(json_encode($footer_images), true);
                //     }

                //     if(!empty($footer_images)) {
                //         $images_html = '<div style="text-align: center; margin-top: 10px;">';
                //         foreach((array)$footer_images as $image) {
                //             $filename = is_array($image) ? ($image['filename'] ?? null) : ($image->filename ?? null);
                //             if($filename) {
                //                 $image_path = asset('storage/uploads/pdf_footer_images/'.$filename);
                //                 $images_html .= '<img src="'.$image_path.'" style="max-height: 50px; margin: 0 5px;">';
                //             }
                //         }
                //         $images_html .= '</div>';
                //         $html_footer .= $images_html;
                //     }
                // }
            }
            $pdf->SetHTMLFooter($html_footer);
        }
//            $html_footer = $template->pdfFooter();
//            $pdf->SetHTMLFooter($html_footer);
        // }

        if ($base_pdf_template === 'brand') {

            $html_header = $template->pdfHeader($base_pdf_template, $this->company, in_array($this->document->document_type_id, ['09']) ? null : $this->document);
            $pdf->SetHTMLHeader($html_header);

            if (($format_pdf === 'ticket') || ($format_pdf === 'ticket_58') || ($format_pdf === 'a5')) {
                $pdf->SetHTMLHeader("");
                $pdf->SetHTMLFooter("");
            }
        }

        if ($base_pdf_template === 'blank' && in_array($this->document->document_type_id, ['09'])) {

            $html_header = $template->pdfHeader($base_pdf_template, $this->company, $this->document);
            $pdf->SetHTMLHeader($html_header);

            $html_footer_blank = $template->pdfFooterBlank($base_pdf_template, $this->document);
            $pdf->SetHTMLFooter($html_footer_blank);
        }

        if ($base_pdf_template === 'default3_929' && in_array($this->document->document_type_id, ['01'])) {
            // Encabezado específico de Factura para la plantilla #929.
            $html_header = $template->pdfHeader($base_pdf_template, $this->company, $this->document);
            $pdf->SetHTMLHeader($html_header);
            $html_footer = $template->pdfFooter($base_pdf_template, $this->document);
            $pdf->SetHTMLFooter($html_footer);
        }

        if ($base_pdf_template === 'distpatch_pharmacy' && in_array($this->document->document_type_id, ['09'])) {
            // Solo para orden de entrega #1192
            $pdf->setAutoTopMargin = 'stretch'; //margen autommatico
            $pdf->autoMarginPadding  = 0;
            $pdf->setAutoBottomMargin = 'stretch';
            $html_header = $template->pdfHeader($base_pdf_template, $this->company, $this->document);
            $pdf->SetHTMLHeader($html_header);
            $html_footer = $template->pdfFooterDispatch($base_pdf_template, $this->document);
            $pdf->SetHTMLFooter($html_footer);
        }

        // para impresion automatica se requiere el resultado en html ya que es lo que se envia a las funciones de impresión
        if($output == 'html') {
            $path_html = app_path('CoreFacturalo'.DIRECTORY_SEPARATOR.'Templates'.
                                             DIRECTORY_SEPARATOR.'pdf'.
                                             DIRECTORY_SEPARATOR.'ticket_html.css');
            $ticket_html = file_get_contents($path_html);
            $pdf->WriteHTML($ticket_html, HTMLParserMode::HEADER_CSS);
            $this->renderMpdfSafely(function () use ($pdf, $html) {
                return $pdf->WriteHTML($html, HTMLParserMode::HTML_BODY);
            });
            return "<style>".$ticket_html.$stylesheet."</style>".$html;
        }
        else {
            $pdf = $this->renderPdfBody($pdf, $stylesheet, $html, $ticketConfig ?? null);

            $helper_facturalo = new HelperFacturalo();

            if($helper_facturalo->isAllowedAddDispatchTicketIndividual($format_pdf, $this->type))
            {
                $helper_facturalo->addDocumentDispatchTicket($pdf, $this->company, $this->document, [
                    $template,
                    $base_pdf_template,
                    $width,
                    ($quantity_rows * 8) + $extra_by_item_description +200,
                ], true);
            }

            if($helper_facturalo->isAllowedAddDispatchTicket($format_pdf, $this->type, $this->document))
            {
                $height = ($quantity_rows * 8) + $extra_by_item_description +200;

                $helper_facturalo->addDocumentDispatchTicket($pdf, $this->company, $this->document, [
                    $template,
                    $base_pdf_template,
                    $width,
                    $height
                ]);
            }
        }

        // echo $html_header.$html.$html_footer; exit();
        $pdfBytes = $this->renderMpdfSafely(function () use ($pdf) {
            return $pdf->output('', 'S');
        });
        if ($output === 'string') return $pdfBytes;
        $this->uploadFile($pdfBytes, 'pdf');
        return $this;
    }


    /**
     * Genera una orden de impresión server-side para la app mozo, evitando que
     * el cliente tenga que descargar el PDF, convertirlo a base64 y consumir
     * /print-orders en un segundo roundtrip.
     *
     * Se invoca tras createPdf y antes del envío a SUNAT: el comprobante se
     * imprime sin esperar la respuesta de la administración tributaria.
     *
     * Reutiliza el PDF que createPdf ya generó (formato definido por el cliente
     * en actions.format_pdf); no regenera nada.
     *
     * El PrintOrderObserver publica la orden en Redis al persistir.
     *
     * Activación: actions.auto_print === true (lo envía la app en el payload).
     *
     * @return array{auto_printed: bool, print_order_id: int|null, reason: string|null}
     */
    public function generatePrintOrder()
    {
        $result = ['auto_printed' => false, 'print_order_id' => null, 'reason' => null];

        // Defensa: si createPdf generó un ticket con despacho individual, deja
        // atributos temporales (is_individual / itemChunk) sobre el modelo que
        // NO son columnas. Se limpian para que el envío a SUNAT no intente
        // persistirlos. No afecta el flujo estable (no existen como columna).
        unset($this->document->is_individual, $this->document->itemChunk);

        if (empty($this->actions['auto_print'])) {
            $result['reason'] = 'disabled';
            return $result;
        }

        // Validación de impresión local: misma regla que PrintOrderController@store.
        // Un fallo aquí NO interrumpe el documento: degrada al fallback del mozo.
        $config = \Modules\Restaurant\Models\RestaurantConfiguration::first();
        if ($config && $config->print_local_enabled && $config->printer_public_ip) {
            $clientIp = $this->actions['client_public_ip'] ?? null;
            if ($clientIp !== $config->printer_public_ip) {
                $result['reason'] = 'ip_mismatch';
                return $result;
            }
        }

        // Resolver impresora: la enviada o la predeterminada
        $printerName = $this->actions['name_printer'] ?? null;
        if (empty($printerName)) {
            $default = \Modules\Restaurant\Models\Printer::where('active', true)
                ->where('is_default', true)
                ->first();
            if (!$default) {
                $result['reason'] = 'no_printer';
                return $result;
            }
            $printerName = $default->name;
        }

        try {
            // El PDF ya fue generado por createPdf en el formato que indica el
            // payload (actions.format_pdf). Se reutiliza tal cual, sin regenerar:
            // el formato a imprimir lo decide el cliente desde el JSON.
            $format = $this->actions['format_pdf'] ?? 'a4';
            if (\App\Services\Fiscal\HkaPdf::applies($this->document) && in_array($format, ['a4', 'a5'], true)) {
                if ($this->document->getConnection()->transactionLevel()) {
                    $result['reason'] = 'pdf_pending';
                    return $result;
                }
                $pdf_b64 = base64_encode(app(\App\Services\Fiscal\HkaPdf::class)->download($this->document, $format));
            } else {
                $pdf_b64 = base64_encode($this->getStorage($this->document->filename, 'pdf'));
            }

            $order = \Modules\Restaurant\Models\PrintOrder::create([
                'name_printer' => $printerName,
                'status'       => 0,
                'pdf_b64'      => $pdf_b64,
            ]);

            $result['auto_printed']   = true;
            $result['print_order_id'] = $order->id;
        } catch (\Throwable $e) {
            Log::error("generatePrintOrder: error generando orden de impresión — {$e->getMessage()}");
            $result['reason'] = 'error';
        }

        return $result;
    }



    /**
     *
     * Agregar altura para ticket de orden de entrega
     *
     * @param  float $append_height
     * @param  $document
     * @return void
     */
    private function appendHeightFromDispatch(&$append_height, $format, $document)
    {
        $base_height = 0;
        $observations = 0;
        $data_affected_document = 0;
        $transfer_reason_type = 0;
        $transport_mode_type = 0;
        $driver = 0;
        $license_plate = 0;
        $reference_height = 0;

        if($format == 'ticket_58')
        {
            $base_height = 80;
            if($document->data_affected_document) $data_affected_document = 25;
        }
        else
        {
            $base_height = 50;
            if($document->data_affected_document) $data_affected_document = 20;
        }

        if($document->observations) $observations = 30;
        // Las referencias se imprimen después de las observaciones en el ticket.
        // Deben formar parte de la altura calculada para que no queden solas en
        // una segunda página cuando el cuerpo ya ocupa casi todo el comprobante.
        if ($document->reference_document) $reference_height += 24;
        if ($document->reference_sale_note_id && $document->sale_note) $reference_height += 24;
        if ($document->reference_order_form_id && $document->order_form) $reference_height += 24;
        elseif ($document->order_form_external) $reference_height += 24;
        $characters_per_line = $format === 'ticket_58' ? 16 : 25;
        $variable_text_height = 0;
        $variable_texts = [
            optional($document->customer)->name,
            optional($document->customer)->address,
            $document->transfer_reason_label,
            $document->origin_address_label,
            $document->delivery_address_label,
            optional($document->transport_mode_type)->description,
            $document->observations,
            data_get($document->driver, 'name'),
            data_get($document->driver, 'number'),
        ];
        foreach ($variable_texts as $text) {
            $text = trim(preg_replace('/\\s+/', ' ', strip_tags((string) $text)));
            if ($text !== '') {
                $wrapped_lines = max(1, (int) ceil(mb_strlen($text) / $characters_per_line));
                $variable_text_height += max(0, $wrapped_lines - 1) * 4;
            }
        }
        if($document->transfer_reason_type) $transfer_reason_type = 6;
        if($document->transport_mode_type) $transport_mode_type = 6;
        if($document->license_plate) $license_plate = 5;

        if($document->driver)
        {
            if($document->driver->number)  $driver += 5;
            if($document->driver->license)  $driver += 5;
        }

        $append_height += $base_height + $observations + $data_affected_document + $reference_height + $variable_text_height + $transfer_reason_type + $transport_mode_type + $driver
                            + $license_plate;

    }


    public function uploadFile($file_content, $file_type)
    {
        $this->uploadStorage($this->document->filename, $file_content, $file_type);
    }





    private function updatePrepaymentDocuments($inputs, ?Document $context = null)
    {
        if (!empty($inputs['prepayments'])) {
            \App\Services\Fiscal\PrepaymentBalance::deduct($context ?? $this->document, $inputs['prepayments']);
        }
    }

    // ######## INICIO PERSISTENCIA FISCAL VENEZUELA ########
    private function savePayments($document, $payments, $isUpdate = false)
    {
        $company = Company::firstOrFail();
        $normalized = [];
        $receiptContexts = [];
        foreach ($payments as $row) {
            validator($row, ['date_of_payment'=>'required|date_format:Y-m-d'])->validate();
            // ######## INICIO MONEDA DEL MEDIO DE COBRO ########
            // ######## INICIO INTERMEDIACION AUTOMATICA DEL COBRO ########
            $existingReceipt = !empty($row['operation_key'])
                ? \App\Models\Tenant\DocumentPayment::where('operation_key', $row['operation_key'])->lockForUpdate()->first() : null;
            $alreadyRecorded = (bool) $existingReceipt;
            // ######## FIN INTERMEDIACION AUTOMATICA DEL COBRO ########
            $origin = !$alreadyRecorded ? \App\Services\Payments\ConvertedReceipt::resolve($document, $row) : null;
            $row['_reused_receipt'] = $alreadyRecorded || (bool) $origin;
            if (!$alreadyRecorded && !$origin && !empty($row['document_id'])) {
                \App\Services\Payments\Classification::error('payments', 'No se puede copiar un cobro registrado de origen no identificado.');
            }
            if ($origin) {
                $row['reference'] = $origin['reference'];
                $row['exchange_rate_source'] = $origin['exchange_rate_source'];
                $row['exchange_rate_date'] = $origin['exchange_rate_date'];
            }
            if (!$alreadyRecorded && !$origin) {
                // ######## INICIO INTERMEDIACION AUTOMATICA DEL COBRO ########
                $method = \App\Services\Payments\MethodCurrency::validateNew($row['payment_method_type_id'] ?? null, (string)$document->currency_type_id, $row, $document->getConnection());
                $row = \App\Services\Payments\Classification::withFinancialIntermediation($row, $method);
                // ######## FIN INTERMEDIACION AUTOMATICA DEL COBRO ########
            }
            // ######## FIN MONEDA DEL MEDIO DE COBRO ########
            $profile = \App\Services\Fiscal\FiscalProfileService::at($company, $row['date_of_payment']);
            // ######## INICIO INTERMEDIACION AUTOMATICA DEL COBRO ########
            if ($existingReceipt) {
                $row = \App\Services\Fiscal\RecordedPaymentAmounts::context($existingReceipt, $row);
                $row['financial_intermediation'] = $row['financial_intermediation'] ?? ($existingReceipt->fiscal_context['decision']['financial_intermediation'] ?? null);
            }
            $decision = $existingReceipt ? ['igtf_status'=>$existingReceipt->igtf_status] : ($origin
                ? ['igtf_status'=>'not_applicable']
                : \App\Services\Fiscal\SpecialTaxpayerPolicy::payment($profile, $row, $row['currency_type_id'] ?? $document->currency_type_id, $row['date_of_payment']));
            // ######## FIN INTERMEDIACION AUTOMATICA DEL COBRO ########
            $row['igtf_status'] = $decision['igtf_status'];
            // ######## INICIO RETIRADA DE EXCEPCION ADMINISTRATIVA IGTF ########
            if ($origin) unset($row['exemption_reason'], $row['exception_basis']);
            // ######## FIN RETIRADA DE EXCEPCION ADMINISTRATIVA IGTF ########
            // Change is derived from the complete set of receipts, never accepted from a client.
            unset($row['change'], $row['_settlement_payment']);
            if (!$existingReceipt) $row = \App\Services\Payments\TenderedReceipt::prepare($row, (bool)$company->igtf_enabled, $company->igtf_rate);
            else unset($row['_tendered_input']);
            // ######## INICIO INTERMEDIACION AUTOMATICA DEL COBRO ########
            $values = $existingReceipt
                ? \App\Services\Fiscal\RecordedPaymentAmounts::forRetry($existingReceipt, $row, $document->currency_type_id, $document->exchange_rate_sale)
                : \App\Services\Fiscal\FiscalAmounts::payment($row, $document->currency_type_id, $document->exchange_rate_sale, (bool)$company->igtf_enabled, $company->igtf_rate);
            if (!$existingReceipt) $values = \App\Services\Payments\TenderedReceipt::withAllocation($values, $row['_tendered_input'] ?? null);
            // Preserve the locked note's closing adjustment before allocating change across the batch.
            if (isset($origin['applied_principal'])) {
                $values = \App\Services\Payments\ReceiptChange::withSettlement($values, $origin['applied_principal']);
            }
            // ######## FIN INTERMEDIACION AUTOMATICA DEL COBRO ########
            $normalized[] = array_merge($row, $values);
            $receiptContexts[] = !$alreadyRecorded && !$origin ? $values['calculation_snapshot']['values'] : null;
        }
        // ######## INICIO CLASIFICACION DE COBROS Y CAJA ########
        $normalized = \App\Services\Payments\ReceiptChange::apply($normalized,
            \App\Support\Exact\Decimal::readRequired($document, $document->total_payable === null ? 'total' : 'total_payable'),
            $document->currency_type_id, \App\Support\Exact\Decimal::readRequired($document, 'total'));
        // ######## FIN CLASIFICACION DE COBROS Y CAJA ########
        foreach ($normalized as $index => $row) {
            $context = $receiptContexts[$index];
            if ($context !== null) $context = array_replace($context, \App\Services\Payments\TenderedReceipt::context($row));
            if ($context !== null && !empty($row['change'])) $context['received_change'] = \App\Support\Exact\Decimal::fraction($row['change']);
            if ($context !== null && isset($row['_settlement_payment'])) $context['settlement_payment'] = $row['_settlement_payment'];
            $record = \App\Services\Fiscal\FiscalDocumentPersistence::payment($document, $row, true, $context);
            if ($this->checkingCalculation) $this->deferredPaymentFiles[] = [$row,$record];
            else $this->saveFilesFromPayments($row, $record, 'documents');
            if (isset($row['payment_destination_id']) && !$record->global_payment) {
                $this->createGlobalPayment($record, $row);
                if ($isUpdate) $this->createCashDocumentPayment($record, true);
            }
        }
    }
    // ######## FIN PERSISTENCIA FISCAL VENEZUELA ########

    /**
     * @param array $inputs
     * @param int   $id
     */
    // ######## INICIO PERSISTENCIA FISCAL VENEZUELA ########
    public function update($inputs,$id)
    {
        return \App\Database\SqlErrors::transaction(\Illuminate\Support\Facades\DB::connection('tenant'), fn () => $this->updateWithinTransaction($inputs, $id));
    }
    // ######## FIN PERSISTENCIA FISCAL VENEZUELA ########
    private function updateWithinTransaction($inputs,$id)
    {

        $this->actions = array_key_exists('actions', $inputs)?$inputs['actions']:[];
        $this->type = @$inputs['type'];
        // ######## INICIO MONEDA DOCUMENTAL DE VENTAS ########
        if ($this->type === 'invoice' && array_key_exists('currency_type_id', $inputs)) {
            \App\Services\SalesDocumentCurrency::validate($inputs['currency_type_id']);
        }
        // ######## FIN MONEDA DOCUMENTAL DE VENTAS ########
        if ($this->type === 'invoice') $inputs=\App\Services\Fiscal\PrepaymentReference::prepare($inputs);
        // dd($inputs);
        switch ($this->type) {
            case 'invoice':
                Company::query()->lockForUpdate()->firstOrFail();
                $document = Document::query()->lockForUpdate()->findOrFail($id);
                $previousPrepayments = clone $document;
                $emission = $document->emission()->lockForUpdate()->first();
                $document->setRelation('emission', $emission);
                \App\Services\Fiscal\DocumentEditPolicy::assertEditable($document);
                // Preserve historical shortfalls, but an edit must not increase them.
                $cashShortfall=null;
                if ($document->fiscal_emission_mode === 'free_form' && $document->payment_condition_id === '01') {
                    $cashShortfall=\App\Services\Fiscal\FiscalDocumentPersistence::freeFormCashShortfall($document,$document->exactBalance(true));
                }
                $requireFullPayment = \App\Services\Fiscal\HkaDomesticInvoicePolicy::applies($document) || \App\Services\SpecialTaxRegimePolicy::requested($inputs);
                if (\App\Services\SpecialTaxRegimePolicy::applies($document) && !$this->webDocuments) \App\Services\Fiscal\FiscalAmounts::error('fiscal_data.special_tax_regime_id', 'Edite el régimen especial desde Comprobantes web.');
                \App\Services\ExportInvoicePolicy::assertInput($inputs, $this->webDocuments);
                \App\Services\ExportInvoicePolicy::assertSameCategory($document, $inputs);
                \App\Services\ThirdPartyInvoicePolicy::assertSameCategory($document, $inputs);
                $inputs = \App\Services\ThirdPartyInvoicePolicy::resolveInput($inputs, $this->webDocuments);
                \App\Services\Fiscal\DocumentEditSettlements::validateInput($document, $inputs);
                $inputs['series'] = \App\Services\SeriesNumbering::normalizeCode($inputs['series'] ?? null);
                $establishmentId = IntegerTransport::positiveKey($document->establishment_id);
                $requestedEstablishmentId = $establishmentId;
                if (array_key_exists('establishment_id', $inputs)) {
                    $requestedEstablishmentId = IntegerTransport::positiveKey($inputs['establishment_id']);
                    if ($requestedEstablishmentId === null) {
                        \App\Services\Fiscal\FiscalAmounts::error('establishment_id', 'Seleccione un identificador de sucursal válido.');
                    }
                }
                if ($inputs['series'] !== $document->series || $inputs['document_type_id'] !== $document->document_type_id
                    || (isset($inputs['number']) && (string) $inputs['number'] !== (string) $document->number)
                    || $requestedEstablishmentId !== $establishmentId) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['series' => 'No se puede cambiar la identidad de un documento registrado.']);
                }
                $inputs['establishment_id'] = $document->establishment_id;
                \App\Services\Fiscal\DocumentEditPolicy::invalidate($document);
                $this->document = $document;
                $inputs['external_id'] = $document->external_id;
                $inputs['issuer'] = $document->issuer;
                $inputs['establishment'] = (array)$document->establishment;
                SalesCustomerIdentityPolicy::assertCustomerAllowed($inputs['customer_id'], \App\Services\ExportInvoicePolicy::isExport(\App\Services\ExportInvoicePolicy::operation($inputs)));
                $addressId = $inputs['customer_address_id'] ?? ($inputs['customer']['address_id'] ?? null);
                if ($addressId && !\App\Models\Tenant\PersonAddress::where('person_id', $inputs['customer_id'])->where('id', $addressId)->exists()) {
                    \App\Services\Fiscal\FiscalAmounts::error('customer_address_id', 'La dirección no pertenece al cliente seleccionado.');
                }
                $inputs['customer'] = \App\Services\Fiscal\FiscalDocumentPersistence::withHkaIdentity(array_replace(\App\CoreFacturalo\Requests\Inputs\Common\PersonInput::set($inputs['customer_id'], $addressId), ['fiscal_profile'=>\App\Services\Fiscal\FiscalProfileService::at(\App\Models\Tenant\Person::findOrFail($inputs['customer_id']), $document->date_of_issue->format('Y-m-d'))]));
                foreach (['user_id', 'payment_condition_id', 'fiscal_environment', 'state_type_id', 'is_editable', 'quotation_id', 'sale_note_id', 'technical_service_id', 'source_module', 'receipt_parent_id'] as $field) {
                    if (array_key_exists($field, $document->getAttributes())) $inputs[$field] = $document->getAttributes()[$field];
                }
                foreach (['order_note_id','dispatch_id','sale_notes_relateds','dispatches_relateds'] as $field) {
                    if (!array_key_exists($field,$document->getAttributes())) continue;
                    $original=$document->getAttributes()[$field];
                    $inputs[$field]=in_array($field,['sale_notes_relateds','dispatches_relateds'],true) && is_string($original)
                        ? json_decode($original,false,512,JSON_THROW_ON_ERROR) : $original;
                }
                $inputs['payments'] = [];
                $inputs['exchange_rate_sale'] = \App\Services\ExchangeRates\ExchangeRateMath::rate($inputs['exchange_rate_sale'], 'exchange_rate_sale');
                if ($document->sales_rate_claim_id) {
                    $inputs['exchange_rate_sale'] = $document->exchange_rate_sale;
                    $inputs['exchange_rate_source'] = $document->exchange_rate_source;
                    $inputs['exchange_rate_date'] = $document->exchange_rate_date;
                }
                $document->fill($inputs);
                $document->save();
                $exchangeRateChanged = $document->wasChanged('exchange_rate_sale');

                // Existing collection schedules and receipt references remain intact.

                $warehouse = Warehouse::where('establishment_id', auth()->user()->establishment_id)->first();
                $inputs['items']=\App\Services\Fiscal\DocumentEditSettlements::restoreLineSnapshots($document,$inputs['items']);

                foreach ($document->items as $it) {
                    \App\Services\Fiscal\InvoiceGlobalInventory::reverseForEdit($it);
                    \App\Services\Fiscal\InvoiceTrackedInventory::reverseForEdit($it);
                    //se usa el evento deleted del modelo - InventoryKardexServiceProvider document_item_delete
                    $it->delete();
                    // $this->restoreStockInWarehpuse($it->item_id, $warehouse->id, $it->quantity);
                }

                // Al editar el item, borra los registros anteriores
                // foreach ($document->items()->get() as $item) {
                //     /** @var \App\Models\Tenant\DocumentItem $item */
                //     DocumentItem::UpdateItemWarehous($item,'deleted');
                //     $item->delete();
                // }
                // $document->items()->delete();

                foreach ($inputs['items'] as $row) {
                    $document->items()->create(in_array($this->type, ['invoice','credit','debit'], true) ? \App\Services\Fiscal\FiscalDocumentPersistence::line($row + ['currency_type_id'=>$document->currency_type_id, 'exchange_rate_sale'=>$document->exchange_rate_sale], \App\Services\ExportInvoicePolicy::isExport(\App\Services\ExportInvoicePolicy::operation($inputs)), $row['_invoice_components'] ?? null, $row['_invoice_is_set'] ?? null) : $row);
                }

                if (isset($inputs['taxes'])) {
                    \App\Services\Fiscal\FiscalDocumentPersistence::otherTaxes($document, $inputs['taxes']);
                } elseif ($exchangeRateChanged) {
                    \App\Services\Fiscal\FiscalDocumentPersistence::revalueOtherTaxes($document);
                }
                \App\Services\Fiscal\FiscalDocumentPersistence::summarize($document);
                \App\Services\Fiscal\IvaRetentionService::savePrevision($document, $inputs['iva_retention_prevision'] ?? null);
                \App\Services\Fiscal\IvaRetentionService::refreshPrevision($document);
                \App\Services\Fiscal\IslrRetentionService::savePrevision($document, $inputs['islr_retention_prevision'] ?? null);
                \App\Services\Fiscal\IslrRetentionService::refreshPrevision($document);
                \App\Services\Fiscal\PrepaymentBalance::restore($previousPrepayments);
                $this->updatePrepaymentDocuments($inputs, $document);

                if($inputs['hotel']){
                    $document->hotel()->update($inputs['hotel']);
                }

                $document->invoice()->update($inputs['invoice']);
                $document->load('invoice');
                // ######## INICIO PERSISTENCIA FISCAL VENEZUELA ########
                \App\Services\Fiscal\FiscalDocumentPersistence::fiscalData($document, $inputs['fiscal_data'] ?? []);
                \App\Services\Fiscal\FiscalDocumentPersistence::summarize($document);
                \App\Services\Fiscal\DocumentEditSettlements::validateTotals($document);
                if ($cashShortfall !== null) \App\Services\Fiscal\FiscalDocumentPersistence::assertFreeFormCashCollection($document,$document->fresh()->exactBalance(true),$cashShortfall,true);
                \App\Services\Fiscal\HkaDomesticInvoicePolicy::assertPaid($document, $requireFullPayment);
                // ######## FIN PERSISTENCIA FISCAL VENEZUELA ########
                $this->document = Document::find($document->id);
                break;
        }
    }

    /**
     * @param array $actions
     *
     * @return $this
     */
    public function setActions($actions = []){
        $this->actions = $actions;;
        return $this;
    }
    /**
     * Carga los elementos segun corresponda.
     *
     * @todo Falta determinar Document para credit e invoice
     *
     * @param      $id
     * @param null $type
     *
     * @return \App\CoreFacturalo\Facturalo
     */
    public function loadDocument($id, $type = null){
        $this->type = $type;
        switch ($this->type) {
            case 'debit':
            case 'credit':
                $this->document = Document::find($id);
                break;
            case 'invoice':
                $this->document = Document::find($id);
                break;
            case 'voided':
                $this->document = Voided::find($id);
                break;
            case 'retention':
                $this->document = Retention::find($id);
                break;
            default:
                $this->document = Dispatch::find($id);
                break;
        }
        return $this;
    }

    // ######## INICIO CALCULOS EXACTOS SAB ########
    private function saveFee($document, $fee)
    {
        \App\Support\Exact\Installments::save($document,array_values($fee));
    }
    // ######## FIN CALCULOS EXACTOS SAB ########

    private function ticketPaymentRowCount($format): int
    {
        if (in_array($format, ['ticket', 'ticket_58', 'ticket_80'], true) && in_array($this->type, ['invoice', 'sale_note'], true)) {
            return 0;
        }

        return count($this->document->payments ?? []);
    }

    public function previewPdf($document = null, $type = null, $format = null, $output = 'pdf') {
        ini_set("pcre.backtrack_limit", "5000000");
        $template = new Template();
        $pdf = new Mpdf();

        $format_pdf = $this->actions['format_pdf'] ?? null;

        $this->document = ($document != null) ? $document : $this->document;
        $format_pdf = ($format != null) ? $format : $format_pdf;
        $this->type = ($type != null) ? $type : $this->type;
        if ($this->document instanceof Document && (string) $this->document->document_type_id === '01') {
            $mode = $this->document->exists ? $this->document->fiscal_emission_mode : $this->company->fiscal_emission_mode;
            $this->document->fiscal_emission_mode = $mode;
            if ($mode === 'digital') $format_pdf = 'ticket';
        }


        if($this->document->document_type_id === '09') {
            if($this->document->qr_url) {
                $qrCode = new QrCodeGenerate();
                $this->document->qr = $qrCode->displayPNGBase64($this->document->qr_url);
            }
        }

        $base_pdf_template = Establishment::find($this->document->establishment_id)->template_pdf;
        if (($format_pdf === 'ticket') OR
            ($format_pdf === 'ticket_58'))
        {
            $base_pdf_template = Establishment::find($this->document->establishment_id)->template_ticket_pdf;
        }

        $pdf_margin_top = 15;
        $pdf_margin_right = 15;
        $pdf_margin_bottom = 15;
        $pdf_margin_left = 15;

        if (in_array($base_pdf_template, ['full_height', 'default3_new','rounded'])) {
            $pdf_margin_top = 5;
            $pdf_margin_right = 5;
            $pdf_margin_bottom = 5;
            $pdf_margin_left = 5;
        }
        if ($base_pdf_template === 'blank' && in_array($this->document->document_type_id, ['09'])) {
            $pdf_margin_top = 15;
            $pdf_margin_right = 5;
            $pdf_margin_bottom = 15;
            $pdf_margin_left = 14;
        }
        if (substr($base_pdf_template, 0, 7) === 'facnova') {
            $pdf_margin_top = 10;
            $pdf_margin_right = 4;
            $pdf_margin_bottom = 5;
            $pdf_margin_left = 15;
        }

        $preview_configuration = [
            'is_preview' => true,
        ];
        $html = $template->pdf($base_pdf_template, $this->type, $this->company, $this->document, $format_pdf, $preview_configuration);

        if (($format_pdf === 'ticket') OR
            ($format_pdf === 'ticket_58'))
        {
            $base_pdf_template = Establishment::find($this->document->establishment_id)->template_ticket_pdf;

            $width = ($format_pdf === 'ticket_58') ? 56 : 78 ;
            if ($format_pdf === 'ticket' || (string) $this->document->document_type_id !== '01') {
                if(config('tenant.enabled_template_ticket_80')) $width = 76;
                if(config('tenant.enabled_template_ticket_70')) $width = 70;
            }

            $company_name      = (strlen($this->company->name) / 20) * 10;
            $company_address   = (strlen($this->document->establishment->address) / 30) * 10;
            $company_number    = $this->document->establishment->telephone != '' ? '10' : '0';
            $customer_name     = strlen($this->document->customer->name) > '25' ? '10' : '0';
            $customer_address  = (strlen($this->document->customer->address ?? '') / 200) * 10;
            $customer_department_id  = ($this->document->customer->department_id == 16) ? 20:0;
            $p_order           = $this->document->purchase_order != '' ? '10' : '0';

            $total_prepayment = (object)$this->document->total_prepayment != '' ? '10' : '0';
            $total_discount = (object)$this->document->total_discount != '' ? '10' : '0';
            $was_deducted_prepayment = $this->document->was_deducted_prepayment ? '10' : '0';

            $total_exportation = (object)$this->document->total_exportation != '' ? '10' : '0';


            $total_exonerated  = (object)$this->document->total_exonerated != '' ? '10' : '0';
            $total_taxed       = (object)$this->document->total_taxed != '' ? '10' : '0';

            $quantity_rows     = count($this->document->items) + $was_deducted_prepayment;
            $document_payments = $this->ticketPaymentRowCount($format_pdf);
            $document_transport     = ($this->document->transport) ? 30 : 0;
            $document_retention     = ($this->document instanceof Document && $this->document->retention_amount > 0) ? 10 : 0;

            // Calcular el height sobre terminos y condiciones
            $terms_condition = preg_replace('/<\/[a-zA-Z0-9]+>/', "\n", $this->document->terms_condition ?? '');
            $terms_condition = preg_replace('/<[^\/][^>]*>/', '', $terms_condition);
            $terms_condition = html_entity_decode($terms_condition);
            $terms_condition = preg_replace("/[\r\n]+/", "\n", $terms_condition);
            $terms_condition = trim($terms_condition);
            $linesTerms = explode("\n", $terms_condition);
            $totalLinesTerms = 0;

            foreach ($linesTerms as $line) {
                $line = trim($line);
                if (strlen($line) > 0) {
                    $wrapped = ceil(strlen($line) / 35);
                    $totalLinesTerms += $wrapped;
                }
            }
            $height_terms = $totalLinesTerms * 2;

            $extra_by_item_additional_information = 0;
            $extra_by_item_description = 0;
            $discount_global = 0;
            foreach ($this->document->items as $it) {
                // ######## INICIO ALTURA DEL DISEÑO DE FACTURA 58 MM ########
                if ($this->type === 'invoice' && $format_pdf === 'ticket_58' && (string) $this->document->document_type_id === '01') {
                    $description = $it->name_product_pdf ?: $it->item->description;
                    $extra_by_item_description += 4 + 4 * max(0, (int) ceil(mb_strlen(strip_tags((string) $description)) / 28) - 1);
                }
                if ($this->type === 'invoice' && $format_pdf === 'ticket' && (string) $this->document->document_type_id === '01'
                    && in_array($base_pdf_template, ['marca_de_agua', 'Plantilla_personalizable'], true)) {
                    $description = $it->name_product_pdf ?: $it->item->description;
                    $extra_by_item_description += 4 + 4 * max(0, (int) ceil(mb_strlen(strip_tags((string) $description)) / 32) - 1);
                }
                // ######## FIN ALTURA DEL DISEÑO DE FACTURA 58 MM ########
                if(strlen($it->item->description)>100){
                    $extra_by_item_description +=24;
                }
                if ($this->type === 'invoice' && in_array($format_pdf, ['ticket','ticket_58'], true) && strlen(\App\Support\Exact\Decimal::represent(\App\Support\Exact\Decimal::read($it, 'quantity'))) > 7) {
                    $extra_by_item_description += 6;
                }
                if ($this->type === 'invoice' && $format_pdf === 'ticket' && in_array($base_pdf_template, ['default','modern-2027'], true)) {
                    $charsPerLine = $base_pdf_template === 'default' ? 32 : 22;
                    $extra_by_item_description += 4 * max(0, (int) ceil(mb_strlen(strip_tags((string) $it->item->description)) / $charsPerLine) - 1);
                }
                if ($it->discounts) {
                    $discount_global = $discount_global + 1;
                }
                if($it->additional_information){
                    $extra_by_item_additional_information += count($it->additional_information) * 5;
                }
            }
            $legends = $this->document->legends != '' ? '10' : '0';

            $quotation_id = ($this->document->quotation_id) ? 15:0;

            $height_legend = 0;

            $append_height = 0;

            if($this->type === 'dispatch')
            {
                $append_height = 15;
                $this->appendHeightFromDispatch($append_height, $format, $this->document);
            }

            $ticketConfig = [
                'mode' => 'utf-8',
                'format' => [
                    $width,
                    80 +
                    // ######## INICIO ALTURA DEL ENCABEZADO DE FACTURA ########
                    (($this->type === 'invoice' && (string) $this->document->document_type_id === '01')
                        ? ($format_pdf === 'ticket_58' ? 12 : 18) : 0) +
                    // ######## FIN ALTURA DEL ENCABEZADO DE FACTURA ########
                    // ######## INICIO ALTURA DEL DESGLOSE IGTF ########
                    (($this->type === 'invoice' && (string) $this->document->document_type_id === '01')
                        ? collect($this->document->taxes ?? [])->where('tax_kind', 'IGTF')->count() * 5 : 0) +
                    // ######## FIN ALTURA DEL DESGLOSE IGTF ########
                    $height_terms + (str_contains($html,'data-pdf-unit-price-rounding') ? 20 : 0) + (($format_pdf === 'ticket_58' && in_array($base_pdf_template, ['default'], true)) ? 6 : 0) + (($format_pdf === 'ticket' && in_array($base_pdf_template, ['default','modern-2027'], true) && $this->type === 'invoice') ? 5 : 0) +
                    (($quantity_rows * 8) + $extra_by_item_description) +
                    // ######## INICIO ESPACIO PARA LOTES EN VISTA PREVIA ########
                    (($this->document instanceof Document && in_array($this->document->document_type_id, ['07','08'], true))
                        ? \App\Support\Exact\PdfNoteLots::ticketExtraHeight($this->document->items) : 0) +
                    // ######## FIN ESPACIO PARA LOTES EN VISTA PREVIA ########
                    ($document_payments * 8) +
                    ($discount_global * 8) +
                    $company_name +
                    $company_address +
                    $company_number +
                    $customer_name +
                    $customer_address +
                    $p_order +
                    $legends +
                    $total_exportation +
                    $total_exonerated +

                    $total_taxed+
                    $total_prepayment +
                    $total_discount +
                    $was_deducted_prepayment +
                    $customer_department_id+
                    $quotation_id+
                    $extra_by_item_additional_information+
                    $height_legend+
                    $document_transport+
                    $append_height+
                    $document_retention
                ],
                'margin_top' => 0,
                'margin_right' => 1,
                'margin_bottom' => 0,
                'margin_left' => 1,
                'default_font' => 'monospace'
            ];
            $pdf = new Mpdf($ticketConfig);
        } elseif ($format_pdf === 'a5' && $this->type === 'invoice' && $this->document->document_type_id === '01'
            && in_array($base_pdf_template, ['default', 'modern-2027', 'marca_de_agua', 'Plantilla_personalizable'], true)) {
            $pdf = new Mpdf([
                'mode' => 'utf-8', 'format' => [210, 148],
                'margin_top' => 2, 'margin_right' => 5, 'margin_bottom' => 10, 'margin_left' => 5,
                'margin_footer' => 3, 'default_font' => 'arial', 'shrink_tables_to_fit' => 1,
            ]);
        }else if($format_pdf === 'a5'){

            $company_name      = (strlen($this->company->name) / 20) * 10;
            $company_address   = (strlen($this->document->establishment->address) / 30) * 10;
            $company_number    = $this->document->establishment->telephone != '' ? '10' : '0';
            $customer_name     = strlen($this->document->customer->name) > '25' ? '10' : '0';
            $customer_address  = (strlen($this->document->customer->address ?? '') / 200) * 10;
            $p_order           = $this->document->purchase_order != '' ? '10' : '0';

            $total_exportation = (object)$this->document->total_exportation != '' ? '10' : '0';


            $total_exonerated  = (object)$this->document->total_exonerated != '' ? '10' : '0';
            $total_taxed       = (object)$this->document->total_taxed != '' ? '10' : '0';
            $quantity_rows     = count($this->document->items);

            $extra_by_item_description = 0;
            $discount_global = 0;
            foreach ($this->document->items as $it) {
                if(strlen($it->item->description)>100){
                    $extra_by_item_description +=24;
                }
                if ($it->discounts) {
                    $discount_global = $discount_global + 1;
                }
            }
            $legends = $this->document->legends != '' ? '10' : '0';


            $height = ($quantity_rows * 8) +
                    ($discount_global * 3) +
                    $company_name +
                    $company_address +
                    $company_number +
                    $customer_name +
                    $customer_address +
                    $p_order +
                    $legends +
                    $total_exportation +
                    $total_exonerated +
                    $total_taxed;
            $diferencia = 148 - (float)$height;

            $pdf = new Mpdf([
                'mode' => 'utf-8',
                'format' => [
                    210,
                    $diferencia + $height
                    ],
                'margin_top' => 2,
                'margin_right' => 5,
                'margin_bottom' => 0,
                'margin_left' => 5,
                'default_font' => 'arial'
            ]);


        } else {

            if ($base_pdf_template === 'brand') {
                $pdf_margin_top = 93.7;
                $pdf_margin_bottom = 74;
            }
            if ($base_pdf_template === 'blank' && in_array($this->document->document_type_id, ['09'])) {
                $pdf_margin_top = 110;
                $pdf_margin_bottom = 125;
            }

            $pdf_font_regular = config('tenant.pdf_name_regular');
            $pdf_font_bold = config('tenant.pdf_name_bold');

            $templateFontDir = app_path('CoreFacturalo'.DIRECTORY_SEPARATOR.'Templates'.
                                             DIRECTORY_SEPARATOR.'pdf'.
                                             DIRECTORY_SEPARATOR.$base_pdf_template.
                                             DIRECTORY_SEPARATOR.'font');

            $regularTtf = $pdf_font_regular
                ? $templateFontDir.DIRECTORY_SEPARATOR.$pdf_font_regular.'.ttf'
                : null;
            $boldTtf = $pdf_font_bold
                ? $templateFontDir.DIRECTORY_SEPARATOR.$pdf_font_bold.'.ttf'
                : null;

            $hasRegularFont = $regularTtf && file_exists($regularTtf);
            $hasBoldFont = $boldTtf && file_exists($boldTtf);

            if ($hasRegularFont) {
                $defaultConfig = (new ConfigVariables())->getDefaults();
                $fontDirs = $defaultConfig['fontDir'];

                $defaultFontConfig = (new FontVariables())->getDefaults();
                $fontData = $defaultFontConfig['fontdata'];

                $customFontData = [
                    'custom_regular' => [
                        'R' => $pdf_font_regular.'.ttf',
                    ],
                    'custom_bold' => [
                        'R' => ($hasBoldFont ? $pdf_font_bold : $pdf_font_regular).'.ttf',
                    ],
                ];

                $pdf = new Mpdf([
                    'fontDir' => array_merge($fontDirs, [$templateFontDir]),
                    'fontdata' => $fontData + $customFontData,
                    'margin_top' => $pdf_margin_top,
                    'margin_right' => $pdf_margin_right,
                    'margin_bottom' => $pdf_margin_bottom,
                    'margin_left' => $pdf_margin_left,
                    'default_font' => 'custom_regular'
                ]);

            } else {
                $pdf = new Mpdf([
                    'margin_top' => $pdf_margin_top,
                    'margin_right' => $pdf_margin_right,
                    'margin_bottom' => $pdf_margin_bottom,
                    'margin_left' => $pdf_margin_left,
                    'default_font' => 'arial'
                ]);
            }
        }

        $stylesheet = $template->pdfStylesheet($base_pdf_template, $this->type, $this->document, $format_pdf);

        if(config('tenant.pdf_template_footer')) {
            $html_footer = '';
            if (($format_pdf != 'ticket') AND ($format_pdf != 'ticket_58')) {
                $html_footer = $template->pdfFooter($base_pdf_template, in_array($this->document->document_type_id, ['09']) ? null : $this->document);
            }
            $pdf->SetHTMLFooter($html_footer);
        }

        if ($base_pdf_template === 'brand') {

            $html_header = $template->pdfHeader($base_pdf_template, $this->company, in_array($this->document->document_type_id, ['09']) ? null : $this->document);
            $pdf->SetHTMLHeader($html_header);

            if (($format_pdf === 'ticket') || ($format_pdf === 'ticket_58') || ($format_pdf === 'a5')) {
                $pdf->SetHTMLHeader("");
                $pdf->SetHTMLFooter("");
            }
        }

        if ($base_pdf_template === 'blank' && in_array($this->document->document_type_id, ['09'])) {

            $html_header = $template->pdfHeader($base_pdf_template, $this->company, $this->document);
            $pdf->SetHTMLHeader($html_header);

            $html_footer_blank = $template->pdfFooterBlank($base_pdf_template, $this->document);
            $pdf->SetHTMLFooter($html_footer_blank);
        }

        if ($base_pdf_template === 'default3_929' && in_array($this->document->document_type_id, ['01'])) {
            // Encabezado específico de Factura para la plantilla #929.
            $html_header = $template->pdfHeader($base_pdf_template, $this->company, $this->document);
            $pdf->SetHTMLHeader($html_header);
            $html_footer = $template->pdfFooter($base_pdf_template, $this->document);
            $pdf->SetHTMLFooter($html_footer);
        }

        if ($base_pdf_template === 'distpatch_pharmacy' && in_array($this->document->document_type_id, ['09'])) {
            // Solo para orden de entrega #1192
            $pdf->setAutoTopMargin = 'stretch'; //margen autommatico
            $pdf->autoMarginPadding  = 0;
            $pdf->setAutoBottomMargin = 'stretch';
            $html_header = $template->pdfHeader($base_pdf_template, $this->company, $this->document);
            $pdf->SetHTMLHeader($html_header);
            $html_footer = $template->pdfFooterDispatch($base_pdf_template, $this->document);
            $pdf->SetHTMLFooter($html_footer);
        }

        // para impresion automatica se requiere el resultado en html ya que es lo que se envia a las funciones de impresión
        if($output == 'html') {
            $path_html = app_path('CoreFacturalo'.DIRECTORY_SEPARATOR.'Templates'.
                                             DIRECTORY_SEPARATOR.'pdf'.
                                             DIRECTORY_SEPARATOR.'ticket_html.css');
            $ticket_html = file_get_contents($path_html);
            $pdf->WriteHTML($ticket_html, HTMLParserMode::HEADER_CSS);
            $this->renderMpdfSafely(function () use ($pdf, $html) {
                return $pdf->WriteHTML($html, HTMLParserMode::HTML_BODY);
            });
            return "<style>".$ticket_html.$stylesheet."</style>".$html;
        }
        else {
            $pdf = $this->renderPdfBody($pdf, $stylesheet, $html, $ticketConfig ?? null);

            $helper_facturalo = new HelperFacturalo();

            if($helper_facturalo->isAllowedAddDispatchTicket($format_pdf, $this->type, $this->document))
            {
                $helper_facturalo->addDocumentDispatchTicket($pdf, $this->company, $this->document, [
                    $template,
                    $base_pdf_template,
                    $width,
                    ($quantity_rows * 8) + $extra_by_item_description
                ]);
            }
        }

        // echo $html_header.$html.$html_footer; exit();
        // $this->uploadFile($pdf->output('', 'S'), 'pdf');
        // return $this;
        $bytes = $this->renderMpdfSafely(fn () => $pdf->output('', 'S'));
        return response($bytes, 200, ['Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="vista-previa-80mm.pdf"', 'Cache-Control' => 'private, no-store']);
    }

    public function setPaymentsPreview($document, $payments, ?Document $existingDocument = null)
    {
        // ######## INICIO MONEDA DEL MEDIO DE COBRO ########
        $historical = $existingDocument ? ($existingDocument->relationLoaded('payments')
            ? $existingDocument->getRelation('payments') : $existingDocument->payments()->whereNull('reversed_at')->get())->keyBy('id') : collect();
        $previewTaxes = $existingDocument ? ($existingDocument->relationLoaded('taxes')
            ? $existingDocument->getRelation('taxes') : $existingDocument->taxes()->get()) : new \Illuminate\Database\Eloquent\Collection();
        $existingIgtf = \App\Support\Exact\Decimal::sum($previewTaxes->where('tax_kind','IGTF')->map(fn ($tax)=>$tax->exactValue('amount')));
        $existingOther = \App\Support\Exact\Decimal::sum($previewTaxes->whereNotIn('tax_kind',['IVA','IGTF'])->map(fn ($tax)=>$tax->exactValue('amount')));
        $normalized = [];
        foreach ($payments as $row) {
            unset($row['change'], $row['_settlement_payment']);
            if ($existingDocument && !empty($row['id'])) {
                $stored = $historical->get($row['id']);
                if (!$stored || $stored->reversed_at) \App\Services\Fiscal\FiscalAmounts::error('payments', 'El cobro no pertenece al comprobante vigente.');
                $normalized[] = array_merge($row, $stored->getAttributes(), ['_reused_receipt'=>true, '_preview_existing'=>$stored]);
                continue;
            }
            // ######## INICIO RETIRADA DE EXCEPCION ADMINISTRATIVA IGTF ########
            \App\Services\Fiscal\RetiredIgtfException::assertNew($row);
            // ######## FIN RETIRADA DE EXCEPCION ADMINISTRATIVA IGTF ########
            // ######## INICIO INTERMEDIACION AUTOMATICA DEL COBRO ########
            if (!\App\Services\Fiscal\PaymentQuote::reused($row)) {
                $row = \App\Services\Payments\Classification::withFinancialIntermediation($row);
            }
            // ######## FIN INTERMEDIACION AUTOMATICA DEL COBRO ########
            if ($this->company instanceof Company) {
                if (\App\Services\Fiscal\PaymentQuote::reused($row)) {
                    $row['igtf_status'] = 'not_applicable';
                } else {
                    $date = $row['date_of_payment'] ?? $document->date_of_issue->format('Y-m-d');
                    $profile = \App\Services\Fiscal\FiscalProfileService::at($this->company, $date);
                    $decisionInput = $row;
                    unset($decisionInput['igtf_status']);
                    $row['igtf_status'] = \App\Services\Fiscal\SpecialTaxpayerPolicy::payment($profile, $decisionInput,
                        $row['currency_type_id'] ?? $document->currency_type_id, $date)['igtf_status'];
                }
            }
            $row = \App\Services\Payments\TenderedReceipt::prepare($row, (bool)($this->company->igtf_enabled ?? false), $this->company->igtf_rate ?? null);
            $values = \App\Services\Fiscal\FiscalAmounts::payment($row, $document->currency_type_id,
                $document->exchange_rate_sale, (bool) ($this->company->igtf_enabled ?? false), $this->company->igtf_rate ?? null);
            $values = \App\Services\Payments\TenderedReceipt::withAllocation($values, $row['_tendered_input'] ?? null);
            $normalized[] = array_merge($row, $values);
        }
        $previewOriginalAmounts = array_map(fn ($row) => !empty($row['_preview_existing']) || \App\Services\Fiscal\PaymentQuote::reused($row)
            ? null : \App\Support\Exact\Decimal::fraction(\App\Support\Exact\Decimal::readRequired($row, 'original_amount')), $normalized);
        if ($existingDocument) {
            foreach ($normalized as $row) if (empty($row['_preview_existing'])) {
                \App\Services\Fiscal\FiscalAmounts::error('payments', 'Los cobros se administran desde Pagos, no desde la edición.');
            }
        } else {
            $normalized = \App\Services\Payments\ReceiptChange::apply($normalized,
                \App\Support\Exact\Decimal::readRequired($document, $document->total_payable === null ? 'total' : 'total_payable'),
                $document->currency_type_id, \App\Support\Exact\Decimal::readRequired($document, 'total'));
        }
        $taxTotal = \App\Support\Exact\Decimal::of(0);
        foreach ($normalized as $previewIndex => $row) {
            if (!empty($row['_preview_existing'])) {
                $document->payments[] = $row['_preview_existing'];
                continue;
            }
            // Recalculate the net snapshot and tax after any cash change, as persistence does.
            $values = \App\Services\Fiscal\FiscalAmounts::payment($row, $document->currency_type_id,
                $document->exchange_rate_sale, (bool) ($this->company->igtf_enabled ?? false), $this->company->igtf_rate ?? null,
                !\App\Services\Fiscal\PaymentQuote::reused($row) && \App\Support\Exact\Decimal::of($row['change'] ?? 0)->isPositive());
            $values = \App\Services\Payments\TenderedReceipt::withAllocation($values, $row['_tendered_input'] ?? null);
            if (isset($row['_settlement_payment'])) {
                $values = \App\Services\Payments\ReceiptChange::withSettlement($values, $row['_settlement_payment']);
            }
            // ######## INICIO PRESENTACION FACTURA A4 ########
            if (!\App\Services\Fiscal\PaymentQuote::reused($row)) {
                $context = \App\Services\Payments\TenderedReceipt::context($row);
                foreach (['requested_total_tendered', 'total_tendered'] as $field) {
                    if (isset($context[$field])) $values['calculation_snapshot']['values'][$field] = $context[$field];
                }
                $values['calculation_snapshot']['values']['tendered_original_amount'] = $context['original_amount'] ?? $previewOriginalAmounts[$previewIndex];
                $values['calculation_snapshot']['values']['received_change'] = \App\Support\Exact\Decimal::fraction(
                    \App\Support\Exact\Decimal::of($row['change'] ?? 0));
            }
            // ######## FIN PRESENTACION FACTURA A4 ########
            $row = array_merge($row, $values);
            $payment = new \App\Models\Tenant\DocumentPayment($row);
            $document->payments[] = $payment;
            $amount = \App\Services\Fiscal\FiscalAmounts::invoiceIgtf($values, $this->company->igtf_rate ?? null, $document->currency_type_id);
            if ($amount->isPositive()) {
                $taxTotal = $taxTotal->plus($amount);
                $previewTaxes->push(new \App\Models\Tenant\DocumentTax(['tax_kind'=>'IGTF', 'code'=>'IGTF',
                    'percentage'=>$this->company->igtf_rate, 'amount'=>\App\Support\Exact\Decimal::represent($amount),
                    'calculation_snapshot'=>\App\Support\Exact\Decimal::snapshot(['amount'=>$amount]),
                    'base'=>\App\Services\Fiscal\FiscalAmounts::invoiceIgtfBase($values, $document->currency_type_id)]));
            }
        }
        if ($taxTotal->isPositive() || $existingIgtf->isPositive()) {
            $D = \App\Support\Exact\Decimal::class;
            $other = $D::read($document, 'total_other_taxes');
            $includedIgtf = $D::min($existingIgtf, $D::max(0, $other->minus($existingOther)));
            $additional = $taxTotal->plus($existingIgtf->minus($includedIgtf));
            $total = $D::read($document, 'total')->plus($additional);
            $document->setRelation('taxes', $previewTaxes);
            $document->setExactValues(['subtotal'=>$total->minus($existingIgtf)->minus($taxTotal), 'total'=>$total,
                'total_other_taxes'=>$other->plus($additional),
                'total_taxes'=>$D::read($document, 'total_taxes')->plus($additional),
                'total_payable'=>$D::of($D::represent($total, 2))]);
        }
        // ######## FIN MONEDA DEL MEDIO DE COBRO ########
    }

    public function SetFeePreview($document, $fee)
    {
        foreach ($fee as $row) {
            $fee = new \App\Models\Tenant\DocumentFee($row);
            $document->fee[] = $fee;
        }
    }

}
