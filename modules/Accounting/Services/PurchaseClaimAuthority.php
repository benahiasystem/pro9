<?php

namespace Modules\Accounting\Services;

use App\Models\Tenant\User;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext, Permissions};
use Modules\Accounting\Support\TenantDB as DB;

/** Extra authority over private unassigned native purchase observations. */
final class PurchaseClaimAuthority
{
    public function actor(int $id, bool $lock = false): User
    {
        $user = User::without('establishment')->whereKey($id)->where('active', true)->where('locked', false)->when($lock, fn($q) => $q->lockForUpdate())->first();
        if (!$user || !$user->isAdmin()) { throw new ApiProblem('FORBIDDEN_ACTION', 'La revisión privada de compras requiere un administrador de SAB autorizado para este libro.', 403); }
        $member = DB::table('accounting_memberships')->where('organization_id', app(CompanyContext::class)->organizationId())->where('company_id', app(CompanyContext::class)->id())->where('user_id', $id)->where('active', true)->when($lock, fn($q) => $q->lockForUpdate())->first();
        $allowed = $member ? app(Permissions::class)->forMembership($member) : [];
        foreach (['company', 'integration', 'review', 'attachments', 'audit'] as $permission) { if (!in_array($permission, $allowed, true)) { throw new ApiProblem('FORBIDDEN_ACTION', 'La cuenta necesita autorización administrativa y contable expresa para revisar compras sin acreditar.', 403); } }
        return $user;
    }
}
