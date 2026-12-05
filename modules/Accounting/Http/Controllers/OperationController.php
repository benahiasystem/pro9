<?php

namespace Modules\Accounting\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Modules\Accounting\Services\OperationService;
use Modules\Accounting\Services\SecurityService;
use Modules\Accounting\Support\ReconciliationScheduleTenant;

final class OperationController extends \App\Http\Controllers\Controller
{
    public function show(Request $request, string $company, string $action, string $key): array
    {
        return ['data' => $this->receipt($request, $action, $key)];
    }

    public function summary(Request $request, string $company, string $action, string $key): JsonResponse
    {
        $receipt = $this->receipt($request, $action, $key);
        $summary = Arr::only($receipt, ['status', 'action', 'operation_key', 'confirmed_at']);
        if ($summary['status'] === 'confirmed') {
            $resourceId = match ($action) {
                'offline.sync', 'entry.create', 'entry.post', 'document.create', 'commercial.advance.propose' => $receipt['result']['id'] ?? null,
                'entry.resolve', 'document.resolve' => $receipt['result']['entity']['id'] ?? null,
                'source.reconcile', 'source.reconcile.scheduled' => $receipt['result']['run_id'] ?? null,
                default => null,
            };
            if (is_string($resourceId) && Str::isUuid($resourceId)) {
                $summary['resource_id'] = $resourceId;
            }
        }

        return response()->json(['data' => $summary])->header('Cache-Control', 'no-store, private');
    }

    private function receipt(Request $request, string $action, string $key): array
    {
        if (OperationService::isScheduleAction($action)) {
            ReconciliationScheduleTenant::assertNative();
        }
        return app(OperationService::class)->status($request->user()->id, $action, $key);
    }

    public function cancel(Request $request, string $company, string $action, string $key): array
    {
        $input = $request->validate(['reason' => 'required|string|min:10|max:2000']);
        $authorizePending = null;
        if (OperationService::isScheduleAction($action)) {
            ReconciliationScheduleTenant::assertNative();
            $authorizePending = fn() => app(SecurityService::class)->requireVerifiedCurrent($request);
        }
        return ['data' => app(OperationService::class)->cancel($request->user()->id, $action, $key, $input['reason'], $authorizePending)];
    }
}
