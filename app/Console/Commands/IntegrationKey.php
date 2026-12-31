<?php

namespace App\Console\Commands;

use App\Models\Tenant\User;
use App\Tenancy\Environment;
use App\Tenancy\Models\Website;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class IntegrationKey extends Command
{
    protected $signature = 'integration:key {website : UUID de la empresa} {user : Administrador}
        {--scope=* : Lectura o escritura, por ejemplo catalogs:read}
        {--label= : Nombre de la integración} {--days=30} {--revoke= : UUID que se va a revocar}';
    protected $description = 'Emitir o revocar una credencial externa de alcance limitado en una empresa de SAB';

    public function handle(Environment $environment): int
    {
        $website = Website::where('uuid', $this->argument('website'))->firstOrFail();
        $environment->tenant($website);
        $db = DB::connection('tenant');
        $actor = User::findOrFail($this->argument('user'));
        $keys = $db->table('integration_keys')->where('user_id', $actor->id);
        if ($id = $this->option('revoke')) {
            if (!Str::isUuid($id) || !$keys->where('id', $id)->whereNull('revoked_at')
                ->update(['revoked_at'=>now(), 'updated_at'=>now()])) {
                $this->error('Credencial inexistente o revocada.');
                return self::FAILURE;
            }
            return self::SUCCESS;
        }
        abort_unless($actor->isAdmin() && $actor->isActive() && !$actor->locked && $actor->establishment_id, 403);
        $data = validator($this->options(), [
            'days'=>'required|integer|min:1|max:90',
            'label'=>'required|string|max:80',
            'scope'=>'required|array|min:1|max:100',
            'scope.*'=>['distinct','regex:/^[a-z][a-z0-9-]{0,64}:(read|write)$/D'],
        ])->validate();
        $token = 'sab_v1_'.bin2hex(random_bytes(32));
        $id = (string) Str::uuid();
        $db->table('integration_keys')->insert([
            'id'=>$id, 'label'=>$data['label'], 'user_id'=>$actor->id,
            'establishment_id'=>$actor->establishment_id, 'token_hash'=>hash('sha256',$token),
            'scopes'=>json_encode($data['scope'], JSON_THROW_ON_ERROR),
            'expires_at'=>now()->addDays((int)$data['days']), 'created_at'=>now(), 'updated_at'=>now(),
        ]);
        $this->line('Identificador '.$id);
        $this->line($token);
        return self::SUCCESS;
    }
}
