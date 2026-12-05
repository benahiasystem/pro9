<?php

namespace Modules\Accounting\Services;

use App\Models\Tenant\User;
use Illuminate\Support\Str;
use Modules\Accounting\Domain\CompanyContext;
use Modules\Accounting\Models\Company;
use Modules\Accounting\Support\TenantDB as DB;

final class AccountingInstallation
{
    public function prepare(User $owner, bool $demo = false, bool $accountant = false): void
    {
        DB::transaction(function () use ($owner, $demo, $accountant) {
            $org = DB::table('accounting_organizations')->first();
            if (!$org) {
                $id = (string) Str::uuid();
                DB::table('accounting_organizations')->insert(['id' => $id, 'name' => 'Organización contable de SAB', 'created_at' => now(), 'updated_at' => now()]);
                $org = DB::table('accounting_organizations')->where('id', $id)->first();
            }
            DB::table('accounting_organization_memberships')->insertOrIgnore([
                'id' => (string) Str::uuid(), 'organization_id' => $org->id, 'user_id' => $owner->id,
                'role' => 'admin', 'active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $source = DB::table('companies')->first();
            if (!$demo && (!$source || !preg_match('/^[VEJPG][0-9]{9}$/D', preg_replace('/[ .-]/', '', strtoupper($source->number))))) {
                throw new \Modules\Accounting\Domain\ApiProblem('ACCOUNTING_SOURCE_REQUIRED', 'La empresa de SAB debe tener un RIF válido para habilitar BenahiaContable.', 422);
            }
            $books = $demo ? [['Empresa de muestra A, C.A.', 'J-00000000-0'], ['Empresa de muestra B, C.A.', 'J-00000000-1']] : [[$source->name ?? 'Empresa de SAB', $source->number ?? 'POR-DEFINIR']];
            foreach ($books as [$name, $tax]) {
                $company = Company::where('organization_id', $org->id)->where('tax_id', $tax)->first();
                if ($company && !$demo && (string) ($company->settings['source_company_id'] ?? '') !== (string) $source->id) {
                    throw new \Modules\Accounting\Domain\ApiProblem('ACCOUNTING_SOURCE_CONFLICT', 'El libro existente requiere revisar su vínculo con SAB.', 409);
                }
                if (!$company && !$demo && Company::query()->whereRaw("settings::jsonb ->> 'source_company_id' = ?", [(string) $source->id])->exists()) {
                    throw new \Modules\Accounting\Domain\ApiProblem('ACCOUNTING_SOURCE_CONFLICT', 'Revisa el RIF del libro existente antes de volver a activar BenahiaContable.', 409);
                }
                if (!$company) {
                    $company = app(CompanyService::class)->create(['name' => $name, 'tax_id' => $tax, 'approval_mode' => 'separate', 'settings' => ['source' => $demo ? 'fictitious' : 'sab', 'source_company_id' => $demo ? null : $source->id ?? null]], $org->id, $owner->id);
                }
                $membership = DB::table('accounting_memberships')->where('company_id', $company->id)->where('user_id', $owner->id)->first();
                if (!$membership) {
                    DB::table('accounting_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org->id, 'company_id' => $company->id, 'user_id' => $owner->id, 'role' => 'admin', 'roles' => json_encode(['admin']), 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
                    $membership = DB::table('accounting_memberships')->where('company_id', $company->id)->where('user_id', $owner->id)->first();
                }
                if ($accountant && !in_array('accountant', app(\Modules\Accounting\Domain\Permissions::class)->roles($membership), true)) {
                    $roles = array_values(array_unique(array_merge(app(\Modules\Accounting\Domain\Permissions::class)->roles($membership), ['accountant'])));
                    DB::table('accounting_memberships')->where('id', $membership->id)->update(['roles' => json_encode($roles), 'version' => $membership->version + 1, 'updated_at' => now()]);
                    app(CompanyContext::class)->run($company, fn() => app(\Modules\Accounting\Services\AuditService::class)->record($owner->id, 'access.bootstrap_accountant', 'user', (string) $owner->id, ['roles' => $roles, 'explicit_cli_option' => true]));
                }
                app(CompanyContext::class)->run($company, fn() => app(CompanyService::class)->defaultChart());
            }
        }, 5);
    }
}
