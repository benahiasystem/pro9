<?php

namespace Modules\Accounting\Support;

use Modules\Accounting\Domain\ApiProblem;

final class NativeSourceTenant
{
    public const REBINDINGS = 'accounting_native_capture_rebindings';

    public static function captureRebinding(object $control): ?object
    {
        if (!TenantDB::getSchemaBuilder()->hasTable(self::REBINDINGS)) { return null; }
        $latest = null;
        $previousHash = null;
        $revision = 0;
        $rows = TenantDB::table(self::REBINDINGS)->where('epoch', $control->epoch)->orderBy('revision')->cursor();
        foreach ($rows as $receipt) {
            if ((int) $receipt->revision !== ++$revision || $receipt->previous_receipt_sha256 !== $previousHash ||
                ($latest && ($receipt->original_server_uuid !== $latest->original_server_uuid ||
                    $receipt->original_tenant_hash !== $latest->original_tenant_hash))) {
                throw self::invalidRebinding();
            }
            $previousHash = self::receiptHash((array) $receipt);
            $latest = $receipt;
        }
        if ($latest && ($latest->restored_server_uuid !== $control->server_uuid ||
            $latest->restored_tenant_hash !== $control->tenant_hash)) {
            throw self::invalidRebinding();
        }
        return $latest;
    }

    public static function receiptHash(array $receipt): string
    {
        $receipt['revision'] = (int) $receipt['revision'];
        return ReconciliationHash::content(['format' => 'accounting.native-capture-rebinding.v1', ...$receipt]);
    }

    private static function invalidRebinding(): ApiProblem
    {
        return new ApiProblem('NATIVE_STREAM_BINDING', 'La cadena de recuperación no corresponde a la captura actual.', 409);
    }

    public static function evidenceIdentity(): string
    {
        $actual = self::identity();
        if (!TenantDB::getSchemaBuilder()->hasTable(self::REBINDINGS)) { return $actual; }
        $control = TenantDB::table('accounting_native_capture_control')->where('id', 1)->first();
        if (!$control || !$control->epoch) { return $actual; }
        $receipt = self::captureRebinding($control);
        if ($receipt === null) { return $actual; }
        $server = TenantDB::selectOne('SELECT ' . NativeChangeContract::POSTGRES_SERVER_IDENTITY . ' AS identity', [], false);
        if ($control->tenant_hash !== $actual || $control->server_uuid !== ($server->identity ?? null)) {
            throw new ApiProblem('PURCHASE_CLAIM_TENANT', 'La identidad física restaurada todavía requiere autorización.', 409);
        }
        return $receipt->original_tenant_hash;
    }

    /** Logical connection binding; a restore at the same endpoint needs its own operational review. */
    public static function identity(): string
    {
        $db = \Illuminate\Support\Facades\DB::connection('tenant');
        $driver = $db->getDriverName();
        $database = match ($driver) {
            'pgsql' => 'current_database()',
            'mysql' => 'DATABASE()',
            default => null,
        };
        $actual = $database === null ? null : $db->selectOne("SELECT $database AS name", [], false);
        if (!$db->getDatabaseName() || !$db->getConfig('host') || ($actual->name ?? null) !== $db->getDatabaseName()) {
            throw new ApiProblem('PURCHASE_CLAIM_TENANT', 'La conexión no acredita el tenant de esta revisión.', 409);
        }
        return ReconciliationHash::content(['format' => 'accounting.native-source-tenant.v1', 'driver' => $db->getDriverName(), 'host' => $db->getConfig('host'), 'port' => (string) ($db->getConfig('port') ?? ($driver === 'pgsql' ? '5432' : '3306')), 'database' => $db->getDatabaseName(), 'prefix' => (string) $db->getTablePrefix()]);
    }
}
