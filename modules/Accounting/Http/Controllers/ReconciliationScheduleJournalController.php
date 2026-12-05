<?php

namespace Modules\Accounting\Http\Controllers;

use Illuminate\Http\Request;
use Modules\Accounting\Services\ReconciliationScheduleJournalService;
use Modules\Accounting\Support\ReconciliationScheduleTenant;

final class ReconciliationScheduleJournalController extends \App\Http\Controllers\Controller
{
    public function index(Request $request, string $company, ReconciliationScheduleJournalService $service): array
    {
        ReconciliationScheduleTenant::assertNative();
        $input = $request->validate(['authorization_id' => 'nullable|uuid', 'page' => 'nullable|integer|min:1|max:10000']);
        return ['data' => $service->listing($input['authorization_id'] ?? null, (int) ($input['page'] ?? 1))];
    }

    public function show(Request $request, string $company, string $id, ReconciliationScheduleJournalService $service): array
    {
        ReconciliationScheduleTenant::assertNative();
        return ['data' => $service->show($id)];
    }
}
