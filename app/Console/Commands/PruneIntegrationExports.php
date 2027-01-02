<?php

namespace App\Console\Commands;

use App\Services\Integration\GenerateExport;
use App\Tenancy\Environment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

final class PruneIntegrationExports extends Command
{
    protected $signature = 'integration:prune-exports';
    protected $description = 'Elimina reportes privados vencidos de la empresa actual';

    public function handle(Environment $environment): int
    {
        $tenant = $environment->tenant()?->uuid;
        if (!$tenant || !Schema::connection('tenant')->hasTable('integration_exports')) {
            return self::SUCCESS;
        }
        $db = DB::connection('tenant');
        $disk = Storage::disk('local');
        $db->table('integration_exports')->where('expires_at','<=',now())
            ->chunkById(100, function ($rows) use ($tenant,$db,$disk) {
                foreach ($rows as $row) {
                    $db->transaction(function () use ($row,$tenant,$db,$disk) {
                        $query = $db->table('integration_exports')->where('id',$row->id)->where('expires_at','<=',now());
                        $job = $query->lockForUpdate()->first();
                        if (!$job) return;
                        $file = GenerateExport::file($tenant,$job->public_id);
                        if (!$disk->exists($file) || $disk->delete($file)) $query->delete();
                    });
                }
            });
        return self::SUCCESS;
    }
}
