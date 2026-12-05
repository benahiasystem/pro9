<?php

namespace Modules\Accounting\Support;

use App\Tenancy\Environment;
use Modules\Accounting\Domain\ApiProblem;

final class WorkspaceBackupTenant
{
    public static function identity(): string
    {
        $tenant = app(Environment::class)->tenant();
        $key = config('accounting.workspace_backup_scope_key') ?? config('app.key');
        if (!$tenant?->id || !is_string($tenant->uuid) || $tenant->uuid === '' || !is_string($key) || $key === '') {
            throw new ApiProblem('TENANT_REQUIRED', 'SAB no pudo acreditar el ámbito de esta copia local.', 409);
        }

        return hash_hmac('sha256', "accounting.workspace-backup.v6\0" . $tenant->id . "\0" . $tenant->uuid, $key);
    }
}
