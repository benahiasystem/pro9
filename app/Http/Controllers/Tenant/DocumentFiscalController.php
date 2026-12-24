<?php
namespace App\Http\Controllers\Tenant;
use App\Http\Controllers\Controller;
use App\Models\Tenant\{Company,Document};
use App\Services\Fiscal\{FiscalDocumentPersistence,HkaEmissionPreparation};
use App\Support\Exact\Decimal;
use Illuminate\Http\Request;
// ######## INICIO PERSISTENCIA FISCAL VENEZUELA ########
class DocumentFiscalController extends Controller
{
    public static function authorizeDocument(Document $document): void
    {
        $user=auth()->user();
        abort_unless($user instanceof \App\Models\Tenant\User && ($user->type==='admin' || (int)$user->establishment_id===(int)$document->establishment_id),403);
    }
    public function retentions($id)
    {
        $document=Document::findOrFail($id);self::authorizeDocument($document);
        return ['success'=>true,'data'=>$document->received_retentions,'document'=>[
            'id'=>$document->id,'customer_id'=>$document->customer_id,'currency_type_id'=>$document->currency_type_id,
            'exchange_rate_sale'=>$document->exchange_rate_sale,'balance'=>\App\Services\Fiscal\NoteRefund::receivable($document),
            'control_number'=>$document->control_number,'number_full'=>$document->number_full,
            'can_register_free_form_control'=>$document->document_type_id==='01' && \App\Services\Fiscal\FreeFormControl::canRegister($document,auth()->user()),
            'iva_retention'=>\App\Services\Fiscal\IvaRetentionService::view($document),
            'islr_retention' => \App\Services\Fiscal\IslrRetentionService::view($document),
            'effective_total_value'=>\App\Services\Fiscal\FiscalNote::remaining($document,'total_value'),
            'effective_total_igv'=>\App\Services\Fiscal\FiscalNote::remaining($document,'total_igv'),
            'effective_total_taxed'=>\App\Services\Fiscal\FiscalNote::remaining($document,'total_taxed'),
            'total_value'=>$document->total_value,'date_of_issue'=>$document->date_of_issue->format('Y-m-d'),
            'islr_concepts'=>\App\Services\Fiscal\IslrRetentionService::available($document) ? \App\Services\Fiscal\IslrRetentionService::concepts() : [],
            'total_taxed'=>$document->total_taxed,
            'total_igv'=>$document->total_igv]];
    }
    public function registerFreeFormControl(Request $request, $id)
    {
        $document=Document::findOrFail($id);
        $document=\App\Services\Fiscal\FreeFormControl::register($document,$request->only(['control_number','evidence_reference']));
        return ['success'=>true,'control_number'=>$document->control_number,
            'message'=>'Control impreso registrado. Las retenciones pendientes de factura se validan por separado.'];
    }
    public function freeFormControl($id)
    {
        $document=Document::findOrFail($id); self::authorizeDocument($document);
        abort_unless(auth()->user()->type==='admin',403);
        return ['data'=>['id'=>$document->id,'number_full'=>$document->number_full,
            'document_type_id'=>$document->document_type_id,'control_number'=>$document->control_number,
            'can_register'=>\App\Services\Fiscal\FreeFormControl::canRegister($document,auth()->user())]];
    }
    public function retentionStore(Request $request)
    {
        $document=Document::findOrFail($request->input('document_id'));self::authorizeDocument($document);
        abort_unless(auth()->user()->type==='admin' || auth()->user()->create_payment,403);
        return ['success'=>true,'data'=>FiscalDocumentPersistence::retention($document,$request->all()), 'iva_retention'=>\App\Services\Fiscal\IvaRetentionService::view($document->fresh()), 'islr_retention'=>\App\Services\Fiscal\IslrRetentionService::view($document->fresh()),'message'=>'Comprobante de retención registrado.'];
    }
    public function upload(Request $request)
    {
        // ########## INICIO MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
        return tenant_storage_transaction(function () use ($request) {
        $request->validate(['document_id'=>'required|integer','file'=>'required|file|mimes:pdf,jpg,jpeg,png|max:5120']);
        $document=Document::findOrFail($request->document_id);self::authorizeDocument($document);
        abort_unless(auth()->user()->type==='admin' || auth()->user()->create_payment,403);
        $path=app(\App\Services\Storage\TenantStorage::class)->disk()->putFileAs('received_retentions/'.$document->id,$request->file('file'),\Illuminate\Support\Str::uuid().'.'.$request->file('file')->extension());
        return ['success'=>true,'attachment'=>$path];

        });
        // ######### FIN MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
    }
    public function prepare($id)
    {
        $document=Document::findOrFail($id);self::authorizeDocument($document);
        abort_unless(auth()->user()->type==='admin',403);
        (new HkaEmissionPreparation())->prepare($document);
        $view = \App\Services\Fiscal\DocumentEmissionView::forDocument($document->fresh());
        return ['success' => true, 'data' => $view, 'fiscal_emission' => $view];
    }
    public function sendHka($id)
    {
        $document = Document::findOrFail($id);
        self::authorizeDocument($document);
        abort_unless(auth()->user()->type === 'admin', 403);
        return ['success' => true, 'message' => 'Venta guardada.',
            'fiscal_emission' => app(\App\Services\Fiscal\HkaEmission::class)->send($document)];
    }
    public function queryHka($id)
    {
        $document = Document::findOrFail($id);
        self::authorizeDocument($document);
        return ['success' => true,
            'fiscal_emission' => app(\App\Services\Fiscal\HkaEmission::class)->query($document)];
    }
    public function queryHkaEmail($id)
    {
        $document = Document::findOrFail($id);
        self::authorizeDocument($document);
        $delivery = app(\App\Services\Fiscal\HkaMail::class)->query($document);
        return ['success' => true, 'message' => $delivery['message'], 'email_delivery' => $delivery];
    }
    public function settings()
    {
        $company=Company::firstOrFail();
        return ['data'=>['enabled'=>(bool)$company->igtf_enabled,'rate'=>$company->igtf_rate]];
    }
    public function settingsStore(Request $request)
    {
        abort_unless(auth()->user() instanceof \App\Models\Tenant\User && auth()->user()->type==='admin',403);
        $data=$request->validate(['enabled'=>'required|boolean','rate'=>'nullable|numeric|gt:0|max:100']);
        if(isset($data['rate'])) $data['rate']=Decimal::input($data['rate'],'rate',8,3);
        if($data['enabled'] && empty($data['rate'])) \App\Services\Fiscal\FiscalAmounts::error('rate','Indique la tasa operativa.');
        \DB::connection('tenant')->transaction(function () use ($data) {
            $company=Company::query()->lockForUpdate()->firstOrFail();
            $previous=$company->only(['igtf_enabled','igtf_rate']);
            $company->forceFill(['igtf_enabled'=>$data['enabled'],'igtf_rate'=>$data['rate'] ?? null])->save();
            $company->getConnection()->table('fiscal_configuration_audits')->insert(['company_id'=>$company->id,'actor_type'=>'tenant',
                'actor_id'=>auth()->id(),'changed_values'=>json_encode(['before'=>$previous,'after'=>$company->fresh()->only(['igtf_enabled','igtf_rate'])]),'changed_fields'=>json_encode(['igtf_enabled','igtf_rate']),
                'fiscal_emission_mode'=>$company->fiscal_emission_mode,'fiscal_environment'=>$company->fiscal_environment,'created_at'=>now()]);
        });
        return ['success'=>true,'message'=>'Configuración IGTF guardada.'];
    }
}
// ######## FIN PERSISTENCIA FISCAL VENEZUELA ########
