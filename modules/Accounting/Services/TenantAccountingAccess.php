<?php

namespace Modules\Accounting\Services;

use App\Models\Tenant\User;
use Illuminate\Support\Facades\Artisan;
use Modules\Accounting\Domain\{ApiProblem, Permissions};
use Modules\Accounting\Models\Company;
use Modules\Accounting\Support\TenantDB as DB;

final class TenantAccountingAccess
{
    public function enabled(): bool
    {
        if (!config('database.connections.tenant') ||
            !DB::getSchemaBuilder()->hasColumn('configurations', 'benahiacontable_enabled')) {
            return false;
        }

        return (bool) DB::table('configurations')->where('id', 1)->value('benahiacontable_enabled');
    }

    public function canOpen(User $user): bool
    {
        return $this->enabled() && $user->active && !$user->locked &&
            DB::table('accounting_memberships')->where('user_id', $user->id)->where('active', true)->exists();
    }

    public function managedBook(User $actor): ?Company
    {
        if (!$actor->isAdmin() || !$actor->active || $actor->locked || !$this->enabled()) {
            return null;
        }

        $book = $this->linkedBook();
        if (!$book) {
            return null;
        }

        $membership = DB::table('accounting_memberships')
            ->where('company_id', $book->id)
            ->where('user_id', $actor->id)
            ->where('active', true)->first();

        return $membership && in_array('users', app(Permissions::class)->forMembership($membership), true) ? $book : null;
    }

    public function linkedBook(): ?Company
    {
        $source = DB::table('companies')->first(['id', 'number']);
        if (!$source) {
            return null;
        }

        return Company::query()->where('tax_id', $source->number)
            ->whereRaw("settings::jsonb ->> 'source_company_id' = ?", [(string) $source->id])
            ->first();
    }

    public function setEnabled(bool $enabled, User $owner): void
    {
        DB::transaction(function () use ($enabled, $owner) {
            $configuration = DB::table('configurations')->where('id', 1)->lockForUpdate()->first();
            if (!$configuration || !$owner->isAdmin() || !$owner->active || $owner->locked) {
                throw new ApiProblem('ACCOUNTING_OWNER_REQUIRED', 'BenahiaContable requiere un administrador activo de la empresa.', 422);
            }

            if ($enabled && $configuration->benahiacontable_enabled && !$this->linkedBook()) {
                throw new ApiProblem('ACCOUNTING_SOURCE_CONFLICT', 'Revisa el vínculo del libro contable antes de modificar el RIF de la empresa.', 409);
            }

            if ($enabled && !$configuration->benahiacontable_enabled) {
                if (Artisan::call('migrate', [
                    '--database' => 'tenant',
                    '--path' => __DIR__ . '/../Database/Migrations',
                    '--realpath' => true,
                    '--force' => true,
                ]) !== 0) {
                    throw new ApiProblem('ACCOUNTING_INSTALL_FAILED', 'No se completó la instalación de BenahiaContable. Vuelve a guardar para reintentar.', 422);
                }
                app(AccountingInstallation::class)->prepare($owner);
            }

            if (!$enabled && $configuration->benahiacontable_enabled) {
                DB::table('accounting_devices')->where('authorized_until', '>', now())->update([
                    'authorized_until' => now(),
                    'updated_at' => now(),
                ]);
            }

            DB::table('configurations')->where('id', 1)->update(['benahiacontable_enabled' => $enabled]);
        });
    }
}
