<?php

namespace Modules\Accounting\Support;

use Modules\Accounting\Domain\ApiProblem;

final class NativeSalesBaselineStorage
{
    public const MANIFESTS = 'accounting_native_sales_baselines';
    public const PAGES = 'accounting_native_sales_baseline_pages';

    public const PAYMENT_MANIFESTS = 'accounting_native_sales_payment_baselines';
    public const PAYMENT_PAGES = 'accounting_native_sales_payment_base_pages';

    private static function tables(bool $payments): array
    {
        return $payments ? [self::PAYMENT_MANIFESTS, self::PAYMENT_PAGES] : [self::MANIFESTS, self::PAGES];
    }

    private static function guards(bool $payments): array
    {
        [$manifests, $pages] = self::tables($payments);
        $prefix = $payments ? 'acct_native_pay_base_' : 'acct_native_base_';
        $immutable = "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Accounting native baseline is immutable'";
        return [
            $prefix . 'update' => [$manifests, 'UPDATE', "BEGIN
                IF OLD.epoch <> NEW.epoch OR OLD.manifest IS NOT NULL OR OLD.manifest_hash IS NOT NULL
                    OR NEW.manifest IS NULL OR NEW.manifest_hash IS NULL THEN
                    $immutable;
                END IF;
            END"],
            $prefix . 'delete' => [$manifests, 'DELETE', $immutable],
            $prefix . 'page_insert' => [$pages, 'INSERT', "BEGIN
                IF NOT EXISTS (SELECT 1 FROM $manifests
                    WHERE epoch = NEW.epoch AND manifest IS NULL AND manifest_hash IS NULL) THEN
                    $immutable;
                END IF;
            END"],
            $prefix . 'page_update' => [$pages, 'UPDATE', $immutable],
            $prefix . 'page_delete' => [$pages, 'DELETE', $immutable],
        ];
    }

    private static function installed(bool $payments): \Illuminate\Support\Collection
    {
        return TenantDB::table('information_schema.TRIGGERS')->whereRaw('TRIGGER_SCHEMA = DATABASE()')
            ->whereIn('TRIGGER_NAME', array_keys(self::guards($payments)))->get()->keyBy('TRIGGER_NAME');
    }

    private static function postgresGuards(bool $payments): array
    {
        [$manifests] = self::tables($payments);
        $conditions = [
            'update' => 'OLD.epoch IS DISTINCT FROM NEW.epoch OR OLD.manifest IS NOT NULL OR OLD.manifest_hash IS NOT NULL '
                .'OR NEW.manifest IS NULL OR NEW.manifest_hash IS NULL',
            'page_insert' => "NOT EXISTS (SELECT 1 FROM public.$manifests WHERE epoch = NEW.epoch AND manifest IS NULL AND manifest_hash IS NULL FOR SHARE)",
        ];
        $prefix = $payments ? 'acct_native_pay_base_' : 'acct_native_base_';
        $result = [];
        foreach (self::guards($payments) as $name => [$table, $event]) {
            $result[$name] = [$table, $event, $conditions[substr($name, strlen($prefix))] ?? null];
        }
        return $result;
    }

    private static function postgresGuard(string $table, string $name): ?object
    {
        return TenantDB::selectOne("SELECT t.tgtype, t.tgenabled, p.prosrc, p.proconfig::text AS settings, l.lanname
            FROM pg_trigger t JOIN pg_class c ON c.oid = t.tgrelid JOIN pg_proc p ON p.oid = t.tgfoid
            JOIN pg_language l ON l.oid = p.prolang
            WHERE c.relnamespace = 'public'::regnamespace AND c.relname = ? AND t.tgname = ?
                AND p.pronamespace = c.relnamespace AND p.proname = ? AND NOT p.prosecdef
                AND NOT t.tgisinternal AND t.tgqual IS NULL AND t.tgnargs = 0 AND t.tgattr::text = ''",
            [$table, $name, $name.'_fn'], false);
    }

    public static function install(bool $payments = false): void
    {
        if (TenantDB::getDriverName() === 'pgsql') {
            foreach (self::postgresGuards($payments) as $name => [$table, $event, $condition]) {
                if (!self::postgresGuard($table, $name)) {
                    PostgresIntegrity::reject($table, $name, $event, 'Accounting native baseline is immutable', $condition);
                }
            }
            self::assertAvailable($payments);
            return;
        }
        $existing = self::installed($payments);
        foreach (self::guards($payments) as $name => [$table, $action, $body]) {
            if (!$existing->has($name)) {
                TenantDB::unprepared("CREATE TRIGGER `$name` BEFORE $action ON `$table` FOR EACH ROW $body");
            }
        }
        self::assertAvailable($payments);
    }

    public static function assertAvailable(bool $payments = false): void
    {
        if (TenantDB::getDriverName() === 'pgsql') {
            $raise = "RAISE EXCEPTION USING ERRCODE = '45000', MESSAGE = 'Accounting native baseline is immutable';";
            foreach (self::postgresGuards($payments) as $name => [$table, $event, $condition]) {
                $row = self::postgresGuard($table, $name);
                $kind = ['INSERT' => 4, 'DELETE' => 8, 'UPDATE' => 16][$event] + 3;
                $body = $condition === null ? $raise : 'IF '.$condition.' THEN '.$raise.' END IF;';
                if (!$row || (int) $row->tgtype !== $kind || $row->tgenabled !== 'O' || $row->lanname !== 'plpgsql'
                    || $row->settings !== '{"search_path=pg_catalog, public, pg_temp"}'
                    || $row->prosrc !== PostgresIntegrity::source($body, '')) {
                    throw self::invalid();
                }
            }
            return;
        }
        $engines = TenantDB::table('information_schema.TABLES')->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->whereIn('TABLE_NAME', self::tables($payments))->pluck('ENGINE');
        $installed = self::installed($payments);
        if ($engines->count() === 2 && $engines->every(fn($engine) => $engine === 'InnoDB')) {
            foreach (self::guards($payments) as $name => [$table, $action, $body]) {
                $row = $installed->get($name);
                if ($row?->EVENT_OBJECT_TABLE === $table && $row->EVENT_MANIPULATION === $action &&
                    $row->ACTION_TIMING === 'BEFORE' && trim($row->ACTION_STATEMENT) === trim($body)) { continue; }
                throw self::invalid();
            }
            return;
        }
        throw self::invalid();
    }

    public static function dropPostgresGuards(bool $payments = false): void
    {
        if (TenantDB::getDriverName() !== 'pgsql') { return; }
        foreach (self::postgresGuards($payments) as $name => [$table]) {
            PostgresIntegrity::drop($table, $name);
        }
    }

    private static function invalid(): ApiProblem
    {
        return new ApiProblem('NATIVE_SALES_BASELINE_SCHEMA', 'El esquema de la línea base de ventas requiere revisión.', 409);
    }
}
