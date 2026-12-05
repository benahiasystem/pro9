<?php

namespace Modules\Accounting\Http\Controllers;

use Illuminate\Http\Request;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext, Permissions};
use Modules\Accounting\Services\{AuditService, CompanyExitExport, SecurityService};
use Modules\Accounting\Support\TenantDB as DB;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class CompanyExitController
{
    public function download(Request $request, CompanyExitExport $exports): BinaryFileResponse
    {
        $context = app(CompanyContext::class);
        $companyId = $context->id();
        $file = $exports->create(function (string $id, string $digest, int $bytes) use ($request, $context, $companyId) {
            DB::transaction(function () use ($request, $context, $companyId, $id, $digest, $bytes) {
                $company = DB::table('accounting_companies')->where('organization_id', $context->organizationId())
                    ->where('id', $companyId)->where('active', true)->lockForUpdate()->first(['id']);
                if (!$company) { throw new ApiProblem('COMPANY_NOT_AVAILABLE', 'La empresa no está disponible.', 403); }
                app(SecurityService::class)->requireVerifiedCurrent($request);
                $membership = DB::table('accounting_memberships')->where('organization_id', $context->organizationId())
                    ->where('company_id', $companyId)->where('user_id', $request->user()->id)->where('active', true)->lockForUpdate()->first();
                if (!$membership || !in_array('backup', app(Permissions::class)->forMembership($membership), true)) {
                    throw new ApiProblem('FORBIDDEN_ACTION', 'Tu rol ya no permite exportar la empresa.', 403);
                }
                app(AuditService::class)->record($request->user()->id, 'company.export.prepared', 'company', $companyId,
                    ['export_id' => $id, 'sha256' => $digest, 'bytes' => $bytes]);
            });
        });

        // The HTTP response streams a sealed file without any later tenant queries.
        register_shutdown_function(static function () use ($file) {
            if (is_file($file['path'])) { @unlink($file['path']); }
        });
        return response()->download($file['path'], 'contabilidad-' . $companyId . '-' . $file['id'] . '.zip', [
            'Content-Type' => 'application/zip', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
            'X-Accounting-Company' => $companyId, 'X-Accounting-Export' => $file['id'],
            'X-Accounting-Export-Bytes' => (string) $file['bytes'], 'X-Accounting-Export-SHA256' => $file['sha256'],
        ])->deleteFileAfterSend(true);
    }
}
