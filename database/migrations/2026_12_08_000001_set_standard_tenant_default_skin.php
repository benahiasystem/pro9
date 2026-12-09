<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $skins = DB::table('system_skins');
        $currentDefault = (clone $skins)->where('is_tenant_default', true)->first();
        $standard = (clone $skins)->where('filename', 'default.css')
            ->where('is_default', true)
            ->where('is_visible_to_clients', true)
            ->first();

        if ($currentDefault?->filename !== 'black.css' || $currentDefault->custom_filename !== null
            || $currentDefault->is_forced || !$standard) {
            return;
        }

        $skins->whereIn('id', [$currentDefault->id, $standard->id])
            ->update(['is_tenant_default' => DB::raw("filename = 'default.css'")]);
    }

    public function down(): void
    {
        // El administrador puede elegir otro tema después de aplicar esta migración.
    }
};
