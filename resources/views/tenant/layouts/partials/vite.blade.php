@php
    // Vite busca el href literal al cargar vistas diferidas. Reutilizar las hojas
    // locales evita que Bootstrap y Element UI se inserten otra vez tras el tema.
    $tenantVite = clone app(\Illuminate\Foundation\Vite::class);
    $origin = request()->getSchemeAndHttpHost();
    $tenantVite->useStyleTagAttributes(static fn ($source, $url) =>
        str_starts_with($url, $origin.'/build/') ? ['href' => substr($url, strlen($origin)), 'data-sab-global' => isset($sabModule) ? '1' : false] : []
    );
@endphp
{{ $tenantVite(['resources/js/app.js']) }}
