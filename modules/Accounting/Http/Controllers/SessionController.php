<?php

namespace Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Services\SecurityService;
use Modules\Accounting\Support\WorkspaceBackupTenant;
final class SessionController extends Controller
{
    public function __construct(private SecurityService $security)
    {
    }
    public function me(Request $r): array
    {
        $u = $r->user();
        $mfaRequired = SecurityService::mfaRequired();
        $webSession = $r->attributes->get('accounting_web_session', false);
        return [
            ...($webSession ? ['csrf_token' => $r->session()->token()] : []),
            'user' => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email],
            'mfa_required' => !$webSession && app(\Modules\Accounting\Domain\Permissions::class)->requiresMfa($u),
            'mfa_disabled' => !$mfaRequired,
            'mfa_session_verified' => !$mfaRequired || $this->security->verified($r, false),
            'mfa_enabled' => $mfaRequired && $this->security->enabled($u->id),
            'mfa_verified' => !$mfaRequired || $this->security->verified($r),
            'server_time' => now()->toIso8601String(),
            'demo' => (bool) config('accounting.demo'),
            'backup_tenant' => WorkspaceBackupTenant::identity(),
        ];
    }
    public function logout(Request $r): array
    {
        $this->security->logout($r);
        return ['success' => true];
    }
    public function enroll(Request $r): array
    {
        $this->requireActiveMfa();
        $v = $r->validate(['password' => 'required|string|max:1024']);
        return $this->security->enroll($r, $v['password']);
    }
    public function confirm(Request $r): array
    {
        $this->requireActiveMfa();
        $v = $r->validate(['code' => 'required|string|max:40']);
        return [...$this->me($r), ...$this->security->confirm($r, $v['code']), 'mfa_enabled' => true, 'mfa_verified' => true, 'mfa_session_verified' => true];
    }
    public function verify(Request $r): array
    {
        $this->requireActiveMfa();
        $v = $r->validate(['code' => 'required|string|max:40']);
        $token = $this->security->verify($r, $v['code']);
        return [...$this->me($r), 'verification_token' => $token, 'mfa_verified' => true, 'mfa_session_verified' => true];
    }

    private function requireActiveMfa(): void
    {
        if (!SecurityService::mfaRequired()) {
            throw new ApiProblem('MFA_DISABLED', 'La verificación en dos pasos está desactivada en BenahiaContable local.', 409);
        }
    }
}
