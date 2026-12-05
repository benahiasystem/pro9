<?php

namespace Modules\Accounting\Http\Controllers;

use Illuminate\Http\Request;
use Modules\Accounting\Domain\{CompanyContext, Permissions};
use Modules\Accounting\Support\TenantDB as DB;
final class MembershipController extends \App\Http\Controllers\Controller
{
    public function index(): array
    {
        $context = app(CompanyContext::class);
        $rows = DB::table('accounting_memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('m.organization_id', $context->organizationId())->where('m.company_id', $context->id())->select('m.id', 'm.user_id', 'm.role', 'm.roles', 'm.active', 'm.version', 'u.name', 'u.email')->orderBy('u.name')->get();
        return ['data' => $rows->map(fn($row) => [...(array) $row, 'roles' => app(Permissions::class)->roles($row), 'permissions' => app(Permissions::class)->forMembership($row)]), 'available_roles' => Permissions::all()];
    }
    public function candidates(Request $request): array
    {
        $query = $request->validate(['q' => 'nullable|string|max:100']);
        $users = DB::table('users')->where('active', true)->where('locked', false);
        if (!empty($query['q'])) {
            $users->where(fn($q) => $q->where('name', 'like', '%' . $query['q'] . '%')->orWhere('email', 'like', '%' . $query['q'] . '%'));
        }
        return ['data' => $users->orderBy('name')->limit(100)->get(['id', 'name', 'email'])];
    }
    public function save(Request $request): array
    {
        $input = $request->validate(['user_id' => 'required|integer|min:1', 'roles' => 'required|array|min:1|max:5', 'roles.*' => 'required|string|distinct|in:' . implode(',', array_keys(Permissions::all())), 'active' => 'required|boolean', 'reason' => 'required|string|min:10|max:1000']);
        return app(\Modules\Accounting\Services\MembershipService::class)->save(
            $request->user(),
            $input,
            trim((string) $request->header('If-Match'), '"'),
        );
    }
}
