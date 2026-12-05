<?php
/** Isolated HTTP/browser data; it never changes a real SAB document. */
require dirname(__DIR__, 3) . '/vendor/autoload.php';
$app = require dirname(__DIR__, 3) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Str;
use Modules\Accounting\Domain\CompanyContext;
use Modules\Accounting\Services\{CompanyService, SabSourceReader};
use App\Support\Exact\Decimal as D;

try {
    if (!app()->environment('testing') || !config('accounting.isolated_tests') || getenv('ACCOUNTING_FIXTURE_LOCKED') !== '1') { throw new RuntimeException('Se requiere el clon privado aislado y el bloqueo de la suite.'); }
    $host = Hyn\Tenancy\Models\Hostname::with('website')->where('fqdn', 'contabilidad.localhost')->firstOrFail();
    $environment = app(Hyn\Tenancy\Environment::class); $environment->hostname($host); $environment->tenant($host->website);
    $db = Illuminate\Support\Facades\DB::connection('tenant');
    if ($db->getConfig('host') !== 'accounting-db' || $db->getDatabaseName() !== 'tenancy_bbc') { throw new RuntimeException('El destino no es la copia privada autorizada.'); }
    foreach ([2, 3] as $id) {
        $actor = App\Models\Tenant\User::without('establishment')->findOrFail($id);
        if (!str_ends_with($actor->email, '.invalid')) { throw new RuntimeException('Las identidades de la prueba deben ser ficticias.'); }
    }
    $organization = $db->table('accounting_organization_memberships')->where('user_id', 3)->where('role', 'admin')->where('active', true)->value('organization_id');
    if (!$organization) { throw new RuntimeException('Falta la organización de pruebas.'); }
    $mode = $argv[1] ?? '';
    if (in_array($mode, ['mutate', 'void-for-confirmation', 'expire-task-verification', 'admin-only', 'review-roles'], true)) {
        $file = dirname(__DIR__, 3) . '/.accounting-isolated/reconciliation-fixture.json'; $fixture = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        $name = $db->table('accounting_companies')->where('id', $fixture['company_id'])->value('name');
        $native = $db->table('documents')->where('id', $fixture['sales']['received']['native_id'])->first();
        if (!is_string($name) || !str_starts_with($name, 'Conciliación ficticia ') || !$native || $native->external_id !== $fixture['sales']['received']['external_id'] || !str_starts_with($native->unique_filename, 'ficticio-reconciliation-')) { throw new RuntimeException('Solo se modifica el origen creado por esta fixture ficticia.'); }
        if (!$db->table('document_payments')->where('id', $fixture['payments']['parent'])->where('document_id', $native->id)->exists()) { throw new RuntimeException('El cobro no pertenece al caso ficticio.'); }
        if ($mode === 'void-for-confirmation') {
            $db->table('documents')->where('id', $native->id)->update(['state_type_id' => App\Models\Tenant\ModelTenant::VOIDED_REJECTED_IDS[0], 'updated_at' => $fixture['to'] . ' 10:00:00']);
            echo "Estado del documento ficticio actualizado; no se modificaron asientos ni capturas.\n"; exit(0);
        }
        if ($mode === 'expire-task-verification') {
            $actors = json_decode(file_get_contents(dirname(__DIR__, 3) . '/.accounting-isolated/clone-access.json'), true, 512, JSON_THROW_ON_ERROR);
            $token = $actors['revisor']['token'] ?? '';
            if (!is_string($token) || strlen($token) < 32) { throw new RuntimeException('Falta la sesión ficticia vigente.'); }
            $changed = $db->table('accounting_auth_grants')->where('user_id', 3)->where('pro9_token_hash', hash('sha256', $token))->where('session_until', '>', now())->update(['expires_at' => now()->subMinute()]);
            if (!$changed) { throw new RuntimeException('No se encontró la verificación ficticia que debe vencer.'); }
            echo "Verificación crítica ficticia vencida; la sesión de consulta se conserva.\n"; exit(0);
        }
        if (in_array($mode, ['admin-only', 'review-roles'], true)) {
            $db->table('accounting_memberships')->where('company_id', $fixture['company_id'])->where('user_id', 3)->update(['roles' => json_encode($mode === 'admin-only' ? ['admin'] : ['admin', 'accountant']), 'version' => $db->raw('version + 1')]);
            echo "Roles actualizados solo para el libro y usuario ficticios.\n"; exit(0);
        }
        $db->table('documents')->where('id', $native->id)->update(['total' => '2320', 'total_value' => '2000', 'total_igv' => '320', 'total_taxes' => '320', 'updated_at' => $fixture['to'] . ' 09:00:00']);
        $db->table('document_payments')->where('id', $fixture['payments']['parent'])->update(['payment' => '200', 'original_amount' => '200']);
        echo "Origen ficticio actualizado; los manifiestos y el libro no se modificaron.\n"; exit(0);
    }
    $from = null; $to = null;
    // Select an empty historical interval in the private copy. Existing source
    // records are neither removed nor changed to make a test pass.
    for ($attempt = 0; $attempt < 40; $attempt++) {
        // A scheduled monthly partition reads its whole calendar month. Select
        // that entire empty interval, not just two empty days inside it.
        $day = sprintf('%04d-%02d-%02d', random_int(2001, 2010), random_int(1, 12), $mode === 'schedule-execution' ? 1 : random_int(2, 25));
        $end = (new DateTimeImmutable($day))->modify($mode === 'schedule-execution' ? 'last day of this month' : '+1 day')->format('Y-m-d');
        $occupied = false;
        foreach (['documents' => 'date_of_issue', 'purchases' => 'date_of_issue', 'document_payments' => 'date_of_payment', 'purchase_payments' => 'date_of_payment'] as $table => $field) {
            if ($db->table($table)->whereBetween($field, [$day, $end])->exists()) { $occupied = true; break; }
        }
        if (!$occupied) { $from = $day; $to = $end; break; }
    }
    if (!$from) { throw new RuntimeException('No se encontró un intervalo vacío para datos ficticios.'); }
    $companies = app(CompanyService::class);
    $make = function (string $prefix) use ($companies, $organization, $db) {
        $company = $companies->create(['name' => $prefix . ' ' . Str::random(7), 'tax_id' => 'J-' . str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT) . '-0', 'tax_profile' => 'ordinary', 'approval_mode' => 'self_control'], $organization, 3);
        $db->table('accounting_memberships')->where('company_id', $company->id)->where('user_id', 3)->update(['roles' => json_encode(['admin', 'accountant'])]);
        $db->table('accounting_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $organization, 'company_id' => $company->id, 'user_id' => 2, 'role' => 'auxiliary', 'roles' => json_encode(['auxiliary']), 'active' => true, 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        return $company;
    };
    $book = $make('Conciliación ficticia'); $foreign = $make('Empresa ajena ficticia'); app(CompanyContext::class)->set($book);
    $nativeCompany = (array) $db->table('companies')->first(); unset($nativeCompany['id']);
    $nativeCompany['name'] = 'Origen ficticio de conciliación'; $nativeCompany['number'] = $book->tax_id;
    $source = $db->table('companies')->insertGetId($nativeCompany); $book->settings = [...$book->settings ?? [], 'source_company_id' => $source]; $book->save(); app(CompanyContext::class)->set($book->fresh());
    $template = (array) $db->table('documents')->first();
    if (!$template) { throw new RuntimeException('Falta la plantilla estructural privada de documento.'); }
    unset($template['id']); $sales = [];
    foreach (['received', 'unreceived', 'payment_only'] as $index => $kind) {
        $date = $kind === 'payment_only' ? (new DateTimeImmutable($from))->modify('-1 day')->format('Y-m-d') : $from;
        $native = array_replace($template, ['external_id' => (string) Str::uuid(), 'unique_filename' => 'ficticio-reconciliation-' . Str::uuid(), 'series' => 'RC-' . strtoupper(Str::random(6)), 'number' => $index + 1, 'document_type_id' => '01', 'date_of_issue' => $date, 'state_type_id' => '01', 'currency_type_id' => $kind === 'unreceived' ? 'USD' : 'VES', 'issuer' => json_encode(['name' => 'Origen ficticio de conciliación', 'number' => $book->tax_id]), 'customer' => json_encode(['name' => 'Cliente ficticio de conciliación', 'number' => 'J-11111111-1']), 'total' => '1160', 'total_value' => '1000', 'total_igv' => '160', 'total_taxes' => '160', 'exchange_rate_sale' => '1', 'calculation_snapshot' => null, 'fiscal_emission_mode' => 'local', 'control_number' => null, 'created_at' => $date . ' 08:00:00', 'updated_at' => $date . ' 08:00:00']);
        if ($kind === 'unreceived') {
            $native = array_replace($native, ['total' => '0.333333333333', 'total_value' => '0.333333333333', 'total_igv' => '0', 'total_taxes' => '0', 'calculation_snapshot' => json_encode(D::snapshot(['total' => D::of(1)->dividedBy(3), 'total_value' => D::of(1)->dividedBy(3), 'total_igv' => 0, 'total_taxes' => 0, 'exchange_rate_sale' => 1]))]);
        }
        $id = $db->table('documents')->insertGetId($native); $case = ['native_id' => $id, 'external_id' => $native['external_id'], 'number' => $native['series'] . '-' . $native['number']];
        if ($kind === 'received') { $case['document_id'] = app(SabSourceReader::class)->receive('sales', $id, 3)['data']->id; }
        $sales[$kind] = $case;
    }
    $paymentTemplate = (array) ($db->table('document_payments')->first() ?? []); unset($paymentTemplate['id']);
    $method = $paymentTemplate['payment_method_type_id'] ?? $db->table('payment_method_types')->value('id');
    if (!$method) { throw new RuntimeException('Falta un método de cobro estructural en el clon.'); }
    $paymentColumns = $db->getSchemaBuilder()->getColumnListing('document_payments');
    $insertPayment = function (int $document, array $extra = []) use ($db, $paymentTemplate, $method, $from, $paymentColumns) {
        $value = array_replace($paymentTemplate, ['document_id' => $document, 'date_of_payment' => $from, 'payment_method_type_id' => $method, 'reference' => 'Conciliación ficticia', 'payment' => '100', 'original_amount' => '100', 'tax_amount' => '0', 'currency_type_id' => 'VES', 'exchange_rate' => '1', 'exchange_rate_source' => 'Evidencia ficticia', 'exchange_rate_date' => $from, 'operation_key' => (string) Str::uuid(), 'receipt_parent_id' => null, 'reversed_at' => null, 'payment_method_snapshot' => '{}', 'fiscal_context' => null, 'change' => '0', 'calculation_snapshot' => null], $extra);
        return $db->table('document_payments')->insertGetId(array_intersect_key($value, array_flip($paymentColumns)));
    };
    $parent = $insertPayment($sales['received']['native_id']);
    $child = $insertPayment($sales['received']['native_id'], ['receipt_parent_id' => $parent, 'payment' => '3', 'original_amount' => '3']);
    $reused = $insertPayment($sales['payment_only']['native_id'], ['payment' => '25', 'original_amount' => '25', 'payment_method_snapshot' => json_encode(['receipt_origin' => ['type' => 'sale_note', 'id' => 999999]])]);
    $result = ['company_id' => $book->id, 'company_name' => $book->name, 'foreign_company_id' => $foreign->id, 'source_company_id' => (string) $source, 'from' => $from, 'to' => $to, 'sales' => $sales, 'payments' => compact('parent', 'child', 'reused'), 'expected_records' => 6];
    $file = dirname(__DIR__, 3) . '/.accounting-isolated/reconciliation-fixture.json'; file_put_contents($file, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)); chmod($file, 0600);
    echo "Fixture de conciliación ficticia preparada en el clon privado.\n";
} catch (Throwable $error) {
    $message = $error instanceof Illuminate\Database\QueryException ? 'La estructura del clon rechazó la fixture de conciliación. Código SQL: ' . ($error->errorInfo[1] ?? 'desconocido') : $error->getMessage();
    fwrite(STDERR, $message . "\n"); exit(1);
}
