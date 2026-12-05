<?php
/** Augments only the marked fictitious reconciliation case in the private clone. */
require dirname(__DIR__, 3) . '/vendor/autoload.php';
$app = require dirname(__DIR__, 3) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Str;
use App\Support\Exact\Decimal as D;
use Modules\Accounting\Domain\CompanyContext;
use Modules\Accounting\Models\{Company, SourceDocument, OpenItem, Settlement, SettlementAllocation};
use Modules\Accounting\Services\{CompanyService, DocumentService, EntryService, SettlementService, TaxConfigurationService};

try {
    if (!app()->environment('testing') || !config('accounting.isolated_tests') || getenv('ACCOUNTING_FIXTURE_LOCKED') !== '1') { throw new RuntimeException('Se requiere el clon privado y el bloqueo exclusivo de la fixture.'); }
    $host = Hyn\Tenancy\Models\Hostname::with('website')->where('fqdn', 'contabilidad.localhost')->firstOrFail();
    $environment = app(Hyn\Tenancy\Environment::class); $environment->hostname($host); $environment->tenant($host->website);
    $db = Illuminate\Support\Facades\DB::connection('tenant'); $root = dirname(__DIR__, 3) . '/.accounting-isolated';
    if ($db->getConfig('host') !== 'accounting-db' || $db->getDatabaseName() !== 'tenancy_bbc') { throw new RuntimeException('No es la copia privada autorizada.'); }
    foreach ([2, 3] as $id) { if (!str_ends_with(App\Models\Tenant\User::without('establishment')->findOrFail($id)->email, '.invalid')) { throw new RuntimeException('Solo usuarios ficticios.'); } }
    $mode = $argv[1] ?? '';
    $fixture = json_decode(file_get_contents($root . ($mode ? '/payment-match-fixture.json' : '/reconciliation-fixture.json')), true, 512, JSON_THROW_ON_ERROR);
    $book = Company::withoutGlobalScopes()->findOrFail($fixture['company_id']); app(CompanyContext::class)->set($book);
    $native = $db->table('documents')->where('id', $fixture['sales']['received']['native_id'])->first();
    if (!str_starts_with($book->name, 'Conciliación ficticia ') || !$native || $native->external_id !== $fixture['sales']['received']['external_id'] || !str_starts_with($native->unique_filename, 'ficticio-reconciliation-')) { throw new RuntimeException('El caso no conserva sus marcas ficticias.'); }
    $parent = (int) $fixture['payments']['parent'];
    if (!$db->table('document_payments')->where('id', $parent)->where('document_id', $native->id)->where('reference', $mode ? 'Vínculo ficticio de pagos' : 'Conciliación ficticia')->exists()) { throw new RuntimeException('El recibo no pertenece a la fixture.'); }
    if ($mode) {
        if ($mode === 'mutate-currency') { $db->table('document_payments')->where('id', $parent)->update(['currency_type_id' => 'USD']); }
        elseif ($mode === 'mutate-amount') { $db->table('document_payments')->where('id', $parent)->update(['payment' => '50']); }
        else { throw new RuntimeException('Modo de prueba no admitido.'); }
        echo "Solo se modificó el pago ficticio marcado.\n"; exit(0);
    }
    $companies = app(CompanyService::class); $accounts = $companies->defaultChart(); $companies->createYear((int) substr($fixture['from'], 0, 4));
    $taxes = app(TaxConfigurationService::class);
    $taxes->addProfile(['profile' => 'ordinary', 'effective_from' => $fixture['from'], 'source_reference' => 'Supuesto ficticio para navegador, no configuración fiscal real.', 'details' => ['input_tax_treatment' => 'deductible', 'spe' => false]], 3);
    $rule = $taxes->createRule(['code' => 'IVA-FICTICIO', 'name' => 'IVA de fixture aislada', 'tax' => 'IVA', 'scenario' => 'invoice', 'rate_percent' => '16', 'effective_from' => $fixture['from'], 'source_reference' => 'Caso didáctico ficticio, no alícuota predeterminada.'], 3);
    $rule = $taxes->approveRule($rule->id, $rule->version, 3);
    $entries = app(EntryService::class);
    $post = function ($entry) use ($entries) {
        $entry = $entries->transition($entry->id, $entry->version, 3, 'submit');
        $entry = $entries->transition($entry->id, $entry->version, 3, 'approve', 'Autocontrol explícito de fixture aislada de vínculos.');
        $entries->post($entry->id, $entry->version, 3, 'match-fixture:' . $entry->id); return $entry->fresh();
    };
    $document = SourceDocument::findOrFail($fixture['sales']['received']['document_id']); $documents = app(DocumentService::class);
    $document = $documents->validate($document->id, $document->version, ['source_confirmed' => true, 'tax_components' => [['tax' => 'IVA', 'rule_id' => $rule->id, 'base' => '1000', 'amount' => '160']]], 3);
    $post($documents->propose($document->id, $document->version, $fixture['from'], ['counterparty' => $accounts['1.1.03']->id, 'base' => $accounts['4.1']->id, 'vat' => $accounts['2.1.02']->id, 'rounding' => $accounts['6.4']->id], 3));
    $item = OpenItem::where('source_document_id', $document->id)->firstOrFail(); $ledger = [];
    foreach (['100', '100', '0.333333333333'] as $index => $amount) {
        $entry = $post(app(SettlementService::class)->prepare(['direction' => 'receipt', 'accounting_date' => $fixture['from'], 'reference' => 'MATCH-FICTICIO-' . ($index + 1), 'third_party_id' => $item->third_party_id, 'cash_account_id' => $accounts['1.1.01']->id, 'currency' => 'VES', 'amount' => $amount, 'exchange_rate' => '1', 'exchange_date' => $fixture['from'], 'exchange_source' => 'Tasa ficticia VES', 'evidence_reference' => 'Recibo ficticio de caja', 'rate_reason' => 'Caso ficticio expresado en moneda del libro.', 'tax_review_reference' => 'Tributos revisados como supuesto ficticio de pruebas.', 'applications' => [['open_item_id' => $item->id, 'original_amount' => $amount, 'measurement_rate' => '1']]], 3));
        $ledger[] = ['entry_id' => $entry->id, 'reference' => $entry->reference, 'allocation_id' => SettlementAllocation::where('journal_entry_id', $entry->id)->firstOrFail()->id, 'settlement_id' => Settlement::where('journal_entry_id', $entry->id)->firstOrFail()->id]; $item = $item->fresh();
    }
    $methodId = null;
    foreach (range('A', 'Z') as $letter) { foreach (range(0, 9) as $digit) { $candidate = $letter . $digit; if (!$db->table('payment_method_types')->where('id', $candidate)->exists()) { $methodId = $candidate; break 2; } } }
    if (!$methodId) { throw new RuntimeException('No hay código libre para un método ficticio; no se sobrescribe el catálogo.'); }
    $db->table('payment_method_types')->insert(['id' => $methodId, 'description' => 'Caja ficticia de vínculos', 'collection_kind' => 'cash', 'currency_type_id' => 'VES', 'cash_currency_type_id' => 'VES', 'is_cash' => 1, 'is_credit' => 0, 'is_active' => 1]);
    $method = ['catalog' => 'payment_method_types', 'id' => $methodId, 'description' => 'Caja ficticia de vínculos', 'collection_kind' => 'cash', 'currency_type_id' => 'VES', 'cash_currency_type_id' => 'VES', 'bank_account_id' => null];
    $db->table('document_payments')->where('id', $parent)->update(['reference' => 'Vínculo ficticio de pagos', 'payment_method_type_id' => $methodId, 'payment_method_snapshot' => json_encode($method)]);
    $destination = $db->table('cash')->insertGetId(['user_id' => 3, 'date_opening' => $fixture['from'], 'time_opening' => '08:00:00', 'state' => 0, 'reference_number' => 'MATCH-' . Str::random(10), 'created_at' => now(), 'updated_at' => now()]);
    $global = $db->table('global_payments')->insertGetId(['fiscal_environment' => $native->fiscal_environment, 'user_id' => 3, 'cash_session_id' => $destination, 'payment_type' => App\Models\Tenant\DocumentPayment::class, 'payment_id' => $parent, 'destination_type' => App\Models\Tenant\Cash::class, 'destination_id' => $destination, 'report_context' => json_encode(['version' => 2, 'method' => $method, 'currency_type_id' => 'VES', 'date' => $fixture['from'], 'direction' => 'income', 'destination_label' => 'Caja histórica ficticia de pruebas'])]);
    $periodic = (array) $db->table('document_payments')->where('id', $parent)->first(); unset($periodic['id']);
    $periodic = array_replace($periodic, ['payment' => '0.333333333333', 'original_amount' => '0.33', 'operation_key' => (string) Str::uuid(), 'reference' => 'Residuo ficticio 1/3', 'calculation_snapshot' => json_encode(D::snapshot(['payment' => D::of(1)->dividedBy(3), 'original_amount' => '0.33', 'tax_amount' => '0', 'exchange_rate' => '1']))]);
    $periodicId = $db->table('document_payments')->insertGetId($periodic);
    $fixture = [...$fixture, 'ledger' => $ledger, 'periodic_payment_id' => $periodicId, 'cash_account_id' => $accounts['1.1.01']->id, 'global_id' => $global, 'cash_destination_id' => $destination, 'method_id' => $methodId];
    file_put_contents($root . '/payment-match-fixture.json', json_encode($fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)); chmod($root . '/payment-match-fixture.json', 0600);
    echo "Fixture de vínculos ficticios preparada dentro del clon privado.\n";
} catch (Throwable $error) {
    fwrite(STDERR, ($error instanceof Illuminate\Database\QueryException ? 'La estructura del clon rechazó la fixture; código SQL ' . ($error->errorInfo[1] ?? 'desconocido') : $error->getMessage()) . "\n"); exit(1);
}
