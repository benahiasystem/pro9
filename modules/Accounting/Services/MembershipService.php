<?php

namespace Modules\Accounting\Services;

use App\Models\Tenant\User;
use Illuminate\Support\Str;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext, Permissions};
use Modules\Accounting\Support\TenantDB as DB;

final class MembershipService
{
    public function save(User $actor, array $input, ?string $version): array
    {
        return DB::transaction(function () use ($actor, $input, $version) {
            $context = app(CompanyContext::class);
            DB::table('accounting_companies')->where('id', $context->id())->lockForUpdate()->first();
            $user = DB::table('users')->where('id', $input['user_id'])->where('active', true)->where('locked', false)->first(['id']);
            if (!$user) {
                throw new ApiProblem('USER_NOT_AVAILABLE', 'El usuario debe existir y estar activo en SAB.');
            }
            $old = DB::table('accounting_memberships')->where('company_id', $context->id())->where('user_id', $user->id)->lockForUpdate()->first();
            if ($old && (string) $old->version !== (string) $version) {
                throw new ApiProblem('VERSION_CONFLICT', 'Los permisos cambiaron. Recarga la lista antes de guardar.', 412);
            }
            $roles = array_values(array_intersect(array_keys(Permissions::all()), $input['roles']));
            if ($old && $old->active && in_array('admin', app(Permissions::class)->roles($old), true) && (!$input['active'] || !in_array('admin', $roles, true))) {
                $others = DB::table('accounting_memberships')->where('company_id', $context->id())->where('user_id', '!=', $user->id)->where('active', true)->get();
                if (!$others->contains(fn($member) => in_array('admin', app(Permissions::class)->roles($member), true))) {
                    throw new ApiProblem('LAST_COMPANY_ADMIN', 'Asigna otro administrador antes de retirar este acceso.');
                }
            }
            $data = ['role' => $roles[0], 'roles' => json_encode($roles), 'active' => $input['active'], 'version' => ($old->version ?? 0) + 1, 'updated_at' => now()];
            if ($old) {
                DB::table('accounting_memberships')->where('id', $old->id)->update($data);
            } else {
                DB::table('accounting_memberships')->insert([...$data, 'id' => (string) Str::uuid(), 'organization_id' => $context->organizationId(), 'company_id' => $context->id(), 'user_id' => $user->id, 'created_at' => now()]);
            }
            DB::table('accounting_devices')->where('company_id', $context->id())->where('user_id', $user->id)->update(['authorized_until' => now(), 'updated_at' => now()]);
            app(AuditService::class)->record($actor->id, 'access.membership_updated', 'user', (string) $user->id, ['previous_roles' => $old ? app(Permissions::class)->roles($old) : [], 'roles' => $roles, 'active' => $input['active'], 'reason' => $input['reason'], 'version' => $data['version']]);
            return ['success' => true, 'version' => $data['version']];
        }, 5);
    }
}
