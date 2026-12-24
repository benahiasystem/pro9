<?php

namespace App\Support;

use App\Models\System\Configuration as SystemConfiguration;
use App\Models\Tenant\Company;
use App\Models\Tenant\Configuration;

class TenantLoginView
{
    public static function data(): array
    {
        $config = SystemConfiguration::first();
        $tenantConfig = Configuration::first();
        if (!$config->use_login_global) {
            $config = $tenantConfig;
        }

        $useLoginGlobal = $config->use_login_global;
        $login = $config->login;
        $loginBgColor = $config->login_bg_color ?? '#ffffff';
        $company = Company::first();

        // El tema pertenece al tenant incluso cuando el fondo y el logo son globales.
        $selectedSkin = !empty($tenantConfig->skin_id) ? $tenantConfig->skin : null;
        $selectedTheme = $tenantConfig->visual->sidebar_theme ?? 'white';
        $path = public_path('json/themes/themes.json');
        $themes = is_file($path) ? json_decode(file_get_contents($path), true) : [];
        $themeColors = $themes[$selectedTheme] ?? null;
        if ($selectedTheme === 'white') {
            $variant = ($selectedSkin->filename ?? null) === 'light.css' ? 'light' : 'default';
            $themeColors = $themeColors[$variant] ?? null;
        }

        return compact('company', 'login', 'useLoginGlobal', 'loginBgColor', 'selectedSkin', 'themeColors', 'selectedTheme');
    }
}
