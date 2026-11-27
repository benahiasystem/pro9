<?php

namespace Tests\Support;

/** Sólo registra bases creadas por este proceso; nunca busca ni elimina otras. */
final class FiscalTemporaryDatabases
{
    private static array $owned = [];
    private static ?int $ownerPid = null;

    public static function register(string $name, \PDO $control): void
    {
        if (!preg_match('/^sab_fiscal_test_[a-f0-9]{12}$/D', $name)) throw new \InvalidArgumentException('Nombre de base temporal inválido.');
        if (self::$ownerPid === null) {
            self::$ownerPid = getmypid();
            register_shutdown_function(static function () use ($control): void {
                if (getmypid() !== self::$ownerPid) return;
                foreach (array_keys(self::$owned) as $database) {
                    try { $control->exec('DROP DATABASE IF EXISTS "' . $database . '" WITH (FORCE)'); }
                    catch (\Throwable $error) { error_log('No se pudo eliminar la base fiscal temporal propia: ' . $database); }
                }
            });
        }
        self::$owned[$name] = true;
    }

    /** Reproduce el esquema de documentos históricos en una copia desechable del fixture. */
    public static function useHistoricalSalesCurrencies(\Illuminate\Database\Connection $db): void
    {
        if (self::$ownerPid !== getmypid() || !isset(self::$owned[$db->getDatabaseName()])) {
            throw new \LogicException('El esquema histórico requiere una base temporal propia.');
        }
        $db->transaction(static function () use ($db): void {
            foreach (['documents', 'sale_notes', 'quotations', 'order_notes'] as $table) {
                $db->statement("ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$table}_currency_ves_check");
            }
            $db->statement('ALTER TABLE configurations DROP COLUMN IF EXISTS sales_documents_ves');
        });
    }

    public static function forget(string $name): void
    {
        unset(self::$owned[$name]);
    }
}
