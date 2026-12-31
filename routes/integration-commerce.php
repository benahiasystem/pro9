<?php

use App\Http\Controllers\Tenant\{DocumentController,DocumentFiscalController,DocumentPaymentController,NoteOperationController,
    PurchaseController,QuotationController,SaleNoteController,SaleNotePaymentController};
use App\Http\Controllers\Tenant\Api\V1\{CommercialController,InventoryActionController};
use App\Http\Middleware\{TenantMutation,IntegrationOperation};
use Illuminate\Support\Facades\Route;
use Modules\Expense\Http\Controllers\{ExpenseController,ExpensePaymentController};
use Modules\Finance\Http\Controllers\IncomeController;
use Modules\Order\Http\Controllers\OrderNoteController;
use Modules\Purchase\Http\Controllers\PurchasePaymentController;

$common = [
    'documents'=>'documents.list_document', 'sale-notes'=>'documents.sale_notes',
    'purchases'=>'purchases.purchases_list', 'quotations'=>'preventa.quotations',
    'order-notes'=>'preventa.order-note', 'expenses'=>'purchases.purchases_expenses',
    'incomes'=>'finance.finances_incomes', 'notes'=>'documents.list_document',
    'inventory/transfers'=>'inventory.inventory_transfers','inventory/devolutions'=>'inventory.inventory_devolutions',
];
$register = static function ($method,$uri,$controller,$operation,$metadata=[]) use ($common) {
    $area = str_starts_with($uri,'inventory/') ? implode('/',array_slice(explode('/',$uri),0,2)) : explode('/',$uri)[0];
    $permission = 'tenant.access:'.$common[$area];
    $parent = $area === 'notes' ? 'documents' : $area;
    $middleware = [$permission];
    if ($method !== 'GET') $middleware[] = TenantMutation::class;
    $middleware[] = IntegrationOperation::class;
    $route = Route::match([$method],$uri,$controller)->middleware($middleware);
    foreach ($route->parameterNames() as $key) {
        $route->where($key,'[1-9][0-9]{0,17}');
    }
    $route->setAction($route->getAction() + ['parent'=>$parent,'operation'=>$operation] + $metadata);
    return $route;
};

foreach ([
    'purchases'=>[PurchaseController::class,'anular'],
    'sale-notes'=>[SaleNoteController::class,'anulate'],
    'quotations'=>[QuotationController::class,'anular'],
    'order-notes'=>[OrderNoteController::class,'voided'],
    'expenses'=>[ExpenseController::class,'voided'],
    'incomes'=>[IncomeController::class,'voided'],
] as $uri=>[$controller,$action]) {
    $register('POST', $uri.'/{id}/void', [$controller,$action], 'void');
}
foreach ([
    'purchases'=>PurchaseController::class, 'quotations'=>QuotationController::class,
    'order-notes'=>OrderNoteController::class, 'sale-notes'=>SaleNoteController::class,
    'expenses'=>ExpenseController::class, 'incomes'=>IncomeController::class,
] as $resource=>$controller) {
    if ($resource !== 'quotations') {
        $register('POST',$resource,[$controller,'store'],'create');
    }
    if ($resource === 'incomes') continue;
    $register('PUT',$resource.'/{id}',[$controller,in_array($resource,['sale-notes','expenses','incomes'],true) ? 'store':'update'],'edit');
}
$register('POST','quotations/{id}/state',[CommercialController::class,'quotationState'],'status');

foreach ([
    'documents'=>[DocumentPaymentController::class, 'document_payments','document_id'],
    'sale-notes'=>[SaleNotePaymentController::class, 'sale_note_payments','sale_note_id'],
    'purchases'=>[PurchasePaymentController::class, 'purchase_payments','purchase_id'],
    'expenses'=>[ExpensePaymentController::class, 'expense_payments','expense_id'],
] as $uri=>[$controller,$payments,$foreign]) {
    $metadata = compact('payments','foreign');
    if ($uri !== 'documents') $register('GET',$uri.'/{id}/payments',[CommercialController::class,'receipts'],'read',$metadata);
    $register('POST',$uri.'/{id}/payments',[$controller,'store'],'payment',$metadata);
    $register('POST',$uri.'/{id}/payments/{payment}/reverse',[$controller,'destroy'],'reverse',$metadata);
}
$register('GET','incomes/{id}/payments',[CommercialController::class,'receipts'],'read',[
    'payments'=>'income_payments','foreign'=>'income_id',
]);

$register('POST','inventory/transfers',[InventoryActionController::class,'transfer'],'transfer');
$register('POST','inventory/transfers/{id}/reverse',[InventoryActionController::class,'reverse'],'transfer');
$register('POST','inventory/devolutions',[InventoryActionController::class,'devolution'],'devolution');

$register('PUT','documents/{id}',[DocumentController::class,'update'],'edit-document');
$register('GET','documents/{id}/notes',[CommercialController::class,'notes'],'read');
$register('GET','documents/{id}/fiscal/status',[CommercialController::class,'emission'],'read');
$register('GET','documents/{id}/fiscal/free-form-control',[DocumentFiscalController::class,'freeFormControl'],'read');
$register('POST','documents/{id}/fiscal/free-form-control',[DocumentFiscalController::class,'registerFreeFormControl'],'control');
$register('POST','documents/{id}/fiscal/prepare',[DocumentFiscalController::class,'prepare'],'prepare');
$register('POST','documents/{id}/fiscal/send-hka',[DocumentFiscalController::class,'sendHka'],'send');
$register('POST','documents/{id}/fiscal/query-email',[DocumentFiscalController::class,'queryHkaEmail'],'query');
foreach (['credit-note','debit-note'] as $kind) {
    $register('POST','documents/{id}/'.$kind,[DocumentController::class,'store'],'note');
}
$register('GET','notes/{id}/operations',[NoteOperationController::class,'records'],'read');
foreach ([
    'refunds'=>'refund','refunds/{refund}/reverse'=>'reverseRefund',
    'adjustments'=>'adjustment','adjustments/{adjustment}/replacement'=>'replacement',
    'annulment'=>'annul','annulment/query'=>'queryAnnulment','annulment/complete'=>'completeAnnulment',
] as $path=>$action) {
    $register('POST','notes/{id}/'.$path,[NoteOperationController::class,$action],'fiscal');
}

$register('POST','documents',[\App\Http\Controllers\Tenant\Api\DocumentController::class,'store'],'new-document');
