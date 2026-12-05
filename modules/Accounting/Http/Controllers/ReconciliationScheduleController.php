<?php

namespace Modules\Accounting\Http\Controllers;

use Illuminate\Http\Request;
use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Services\{ReconciliationScheduleGrantService, SecurityService};
use Modules\Accounting\Support\ReconciliationScheduleTenant;

final class ReconciliationScheduleController extends \App\Http\Controllers\Controller
{
    public static function inputRules(string $action): array
    {
        $rules = ['reason' => 'required|string|min:10|max:2000', 'consent' => 'required|accepted'];
        // Alternation pipes inside a regex must not be split as rule separators.
        return $rules + ($action === 'configure' ? [
            'binding_hash' => 'required|string|size:64|regex:/^[a-f0-9]+$/',
            'plan' => 'required|array:daily_time,include_previous_day,recent_months,historical_months',
            'plan.daily_time' => ['required', 'string', 'regex:/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/'],
            'plan.include_previous_day' => 'required|boolean', 'plan.recent_months' => 'required|integer|between:0,12',
            'plan.historical_months' => 'present|array|max:4',
            'plan.historical_months.*' => ['required', 'string', 'regex:/^(?:20[0-9]{2}|2100)-(?:0[1-9]|1[0-2])$/', 'distinct'],
        ] : ['authorization_id' => 'required|uuid', 'authorization_hash' => 'required|string|size:64|regex:/^[a-f0-9]+$/']);
    }

    public function show(Request $r, ReconciliationScheduleGrantService $service): array
    {
        ReconciliationScheduleTenant::assertNative();
        return ['data' => $service->view()];
    }

    public function decide(Request $r, string $company, string $action, ReconciliationScheduleGrantService $service): array
    {
        ReconciliationScheduleTenant::assertNative(); app(SecurityService::class)->requireVerified($r);
        $input = $r->validate(self::inputRules($action)); $input['consent'] = true;
        if ($action === 'configure') { $input['plan']['recent_months'] = (int) $input['plan']['recent_months']; $input['plan']['include_previous_day'] = (bool) $input['plan']['include_previous_day']; }
        $version = trim((string) $r->header('If-Match'), '"');
        if (!preg_match('/^[1-9][0-9]{0,8}$/D', $version)) { throw new ApiProblem('VERSION_REQUIRED', 'Consulta la versión de la programación antes de decidir.', 428); }
        return ['data' => $service->decide((int) $version, $action, $input, $r->user()->id, $r->header('Idempotency-Key'), fn() => app(SecurityService::class)->requireVerifiedCurrent($r))];
    }
}
