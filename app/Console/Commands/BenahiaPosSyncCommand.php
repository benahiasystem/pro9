<?php

namespace App\Console\Commands;

use App\Services\System\BenahiaPosConfigurationService;
use App\Services\System\BenahiaPosLogoService;
use Illuminate\Console\Command;

class BenahiaPosSyncCommand extends Command
{
    protected $aliases = ['vendeya:sync'];

    protected $signature = 'benahiapos:sync';

    protected $description = 'Reaplica el logo configurado de BenahiaPOS sobre los archivos del build.';

    public function handle(BenahiaPosConfigurationService $configService, BenahiaPosLogoService $logoService): int
    {
        if (!$logoService->isBuildPresent()) {
            $this->comment('BenahiaPOS no está desplegado en public/benahiapos; se omitió la sincronización de logos.');

            return self::SUCCESS;
        }

        $logoService->ensureHtaccess();
        $config = $configService->get();

        if ((bool) ($config['useSystemLogo'] ?? true)) {
            $logoService->applySystemLogo();
            $this->info($logoService->hasSystemLogo()
                ? 'Logo del System reaplicado en BenahiaPOS.'
                : 'El System no tiene logo; se dejó el logo por defecto de BenahiaPOS.');
        } elseif ($logoService->hasCustomLogo()) {
            $logoService->applyCustomLogo();
            $this->info('Logo personalizado reaplicado en BenahiaPOS.');
        } else {
            $logoService->restoreDefaultLogo();
            $this->info('Se restauró el logo predeterminado de BenahiaPOS.');
        }

        return self::SUCCESS;
    }
}
