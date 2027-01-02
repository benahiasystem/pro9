<?php

namespace App\Services\Integration;

use App\Models\Tenant\User;
use App\Tenancy\Environment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class GenerateExport implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $timeout = 180;
    public int $tries = 3;
    public array $backoff = [20, 60];

    public function __construct(private string $tenant, private string $ticket)
    {
        $this->onQueue('integration-reports');
    }

    public static function file(string $tenant, string $ticket): string
    {
        if (!Str::isUuid($ticket)) {
            throw new \InvalidArgumentException('Identificador de trabajo inválido.');
        }
        return 'private/integration/'.hash('sha256',$tenant).'/'.$ticket.'.csv';
    }

    public function handle(Environment $environment): void
    {
        // SAB's queue hooks set and clear the tenant before and after every job.
        if ($environment->tenant()?->uuid !== $this->tenant) {
            throw new \LogicException('El trabajador requiere el contexto de la empresa del reporte.');
        }
        $db = DB::connection('tenant');
        $target = self::file($this->tenant, $this->ticket);
        $disk = Storage::disk('local');
        $db->transaction(function () use ($db, $target, $disk) {
            $rows = $db->table('integration_exports')->where('public_id',$this->ticket);
            $job = $rows->lockForUpdate()->first();
            if (!$job || $job->status !== 'queued') return;
            if (now()->gte($job->expires_at)) {
                $rows->update(['status'=>'expired','updated_at'=>now()]);
                return;
            }
            $user = User::whereKey($job->user_id)->where('establishment_id',$job->establishment_id)
                ->where('active',true)->where('locked',false)->first();
            $key = $job->key_id ? $db->table('integration_keys')->where('id',$job->key_id)
                ->where('user_id',$job->user_id)->where('establishment_id',$job->establishment_id)
                ->whereNull('revoked_at')->where('expires_at','>',now())->first() : null;
            $valid = $job->key_id
                ? $key && in_array('reports:write',json_decode($key->scopes,true,16,JSON_THROW_ON_ERROR),true)
                : config('integration.user_tokens');
            if (!config('integration.enabled') || !config('integration.exports') || !$valid
                || \App\Models\Tenant\Configuration::firstOrFail()->isLockedTenant()
                || !$user || !$user->isAdmin() || !ReportSource::allowed($user,$job->report)) {
                $rows->update(['status'=>'denied','updated_at'=>now()]);
                return;
            }
            $stream = tmpfile();
            if (!$stream) throw new \RuntimeException('No se pudo crear el archivo temporal.');
            try {
                $count = ReportSource::write($job, $stream);
                rewind($stream);
                $hash = hash_init('sha256');
                hash_update_stream($hash, $stream);
                rewind($stream);
                if (!$disk->put($target, $stream, 'private')) {
                    throw new \RuntimeException('No se pudo guardar el reporte.');
                }
                $rows->update(['status'=>'ready','rows'=>$count,'checksum'=>hash_final($hash),'updated_at'=>now()]);
            } finally {
                if (is_resource($stream)) fclose($stream);
            }
        });
    }

    public function failed(\Throwable $exception): void
    {
        if (app(Environment::class)->tenant()?->uuid !== $this->tenant) return;
        DB::connection('tenant')->table('integration_exports')->where('public_id',$this->ticket)
            ->where('status','queued')->update(['status'=>'failed','updated_at'=>now()]);
    }
}
