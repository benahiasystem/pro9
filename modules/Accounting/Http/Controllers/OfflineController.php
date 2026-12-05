<?php

namespace Modules\Accounting\Http\Controllers;

use Illuminate\Http\Request;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext, Permissions};
use Modules\Accounting\Models\{Device};
use Modules\Accounting\Services\{AuditService, EntryService, OperationService, WorkspaceService};
use Modules\Accounting\Support\TenantDB as DB;
use Modules\Accounting\Support\WorkspaceBackupTenant;
use Modules\Accounting\Support\WorkspaceAuthorizationSigner;
final class OfflineController extends \App\Http\Controllers\Controller
{
    public function prepare(Request $r): array
    {
        $input = $r->validate(['device_id' => 'required|uuid', 'authorization_challenge' => 'nullable|uuid', 'name' => 'required|string|max:100', 'period' => 'required|date_format:Y-m', 'from' => 'required_with:to|date_format:Y-m-d', 'to' => 'required_with:from|date_format:Y-m-d']);
        $tenant = WorkspaceBackupTenant::identity();
        $signer = WorkspaceAuthorizationSigner::configured();
        $package = [...app(WorkspaceService::class)->prepare($r->user(), $input), 'backup_tenant' => $tenant];
        $package['authorization'] = $signer->seal($package, $r->getSchemeAndHttpHost(), $input['authorization_challenge'] ?? null);
        return ['data' => $package];
    }
    public function authorization(Request $r, string $company, string $device): array
    {
        $registered = Device::where('user_id', $r->user()->id)->where('device_id', $device)->first();
        if ($registered?->revoked_at) {
            throw new ApiProblem('DEVICE_REVOKED', 'Este equipo fue revocado. Los borradores de su copia permanecen cifrados.', 403);
        }
        $now = now();
        if (!$registered?->authorized_until || $registered->authorized_until->lessThanOrEqualTo($now)) {
            throw new ApiProblem('OFFLINE_AUTHORIZATION_EXPIRED', 'Vuelve a autorizar el equipo con SAB para abrir su copia local.', 403);
        }
        return ['data' => [
            'device_id' => $registered->device_id,
            'expires_at' => $registered->authorized_until->toIso8601String(),
            'server_time' => $now->toIso8601String(),
        ]];
    }
    public function sync(Request $r): array
    {
        $v = $r->validate(['device_id' => 'required|uuid', 'entity_id' => 'nullable|uuid', 'base_version' => 'nullable|integer|min:1', 'local_id' => 'required|uuid']);
        $draft = \Modules\Accounting\Support\EntryInput::validate($r);
        $selection = app(\Modules\Accounting\Services\LocalSelectionService::class)->validate($r->input('local_selection'), 'entry', $v['local_id']);
        $payload = [...$draft, 'entity_id' => $v['entity_id'] ?? null, 'base_version' => $v['base_version'] ?? null, 'device_id' => $v['device_id']];
        if ($selection !== null) {
            $payload['local_selection'] = $selection;
        }
        return ['data' => DB::transaction(function () use ($r, $v, $draft, $selection, $payload) {
            $device = Device::where('user_id', $r->user()->id)->where('device_id', $v['device_id'])->lockForUpdate()->first();
            if (!$device || $device->revoked_at || !$device->authorized_until || $device->authorized_until->isPast()) {
                throw new ApiProblem('OFFLINE_AUTHORIZATION_EXPIRED', 'Vuelve a autorizar este equipo en línea. Tus borradores locales se conservan.', 403);
            }
            app(Permissions::class)->require($r->user(), 'draft');
            return app(OperationService::class)->execute($r->user()->id, 'offline.sync', $r->header('Idempotency-Key'), $payload, function () use ($r, $v, $draft, $selection) {
                $service = app(EntryService::class);
                if (!empty($v['entity_id'])) {
                    if (empty($v['base_version'])) {
                        throw new ApiProblem('VERSION_REQUIRED', 'Falta la versión del borrador preparado.', 428);
                    }
                    $entry = $service->edit($v['entity_id'], $draft, $v['base_version'], $r->user()->id);
                } else {
                    $entry = $service->create($draft, $r->user()->id);
                }
                $receipts = app(\Modules\Accounting\Services\LocalSelectionService::class)->record($r->user()->id, $selection, 'entry', $entry->id);
                app(AuditService::class)->record($r->user()->id, 'offline.draft_synchronized', 'journal_entry', $entry->id, ['device_id' => $v['device_id'], 'local_id' => $v['local_id'], ...($selection ? ['local_selection_tip' => $selection['tip_id'], 'selection_receipts' => $receipts] : [])]);
                return [...$service->resource($entry), ...($selection ? ['local_selection_receipts' => $receipts] : [])];
            });
        }, 5)];
    }
    public function devices(Request $r): array
    {
        return ['data' => Device::where('user_id', $r->user()->id)->orderByDesc('last_seen_at')->get()];
    }
    public function revoke(Request $r, string $company, string $id): array
    {
        $device = Device::whereKey($id)->where('user_id', $r->user()->id)->firstOrFail();
        $device->revoked_at = now();
        $device->save();
        app(AuditService::class)->record($r->user()->id, 'offline.revoked', 'device', $id, []);
        return ['success' => true];
    }
}
