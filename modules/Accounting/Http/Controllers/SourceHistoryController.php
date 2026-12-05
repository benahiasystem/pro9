<?php

namespace Modules\Accounting\Http\Controllers;

use Illuminate\Http\Request;
use Modules\Accounting\Services\{NativePurchaseHistory, NativeSalesHistory};
use Modules\Accounting\Services\SourceHistoryService;

final class SourceHistoryController extends \App\Http\Controllers\Controller
{
    public function index(Request $request, string $company, string $id, SourceHistoryService $history): array
    {
        $v = $request->validate(['page' => 'nullable|integer|min:1|max:100000']);
        return $history->listing($id, $v['page'] ?? 1);
    }
    public function show(Request $request, string $company, string $id, string $version, SourceHistoryService $history): array
    {
        return ['data' => $history->show($id, $version)];
    }
    public function revision(Request $request, string $company, string $id, int $revision, SourceHistoryService $history): array
    {
        return ['data' => $history->revision($id, $revision)];
    }
    public function nativeSales(Request $request, string $company, string $id, NativeSalesHistory $history): array
    {
        $input = $request->validate(['before' => 'nullable|uuid']);
        return $history->listing($id, $request->user()->id, $input['before'] ?? null);
    }
    public function nativePurchases(Request $request, string $company, string $id, NativePurchaseHistory $history): array
    {
        $input = $request->validate(['revision' => 'required|integer|min:1|max:4294967295', 'before' => 'nullable|uuid']);
        return $history->listing($id, (int) $input['revision'], $request->user()->id, $input['before'] ?? null);
    }
}
