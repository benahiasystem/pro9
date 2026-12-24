@php
use Illuminate\Support\Facades\Storage;
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">

<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="googlebot" content="noindex">
    <meta name="robots" content="noindex">

    {{--    <title>{{ config('app.name', 'Facturación Electrónica') }}</title>--}}
    <title>{{ data_get($vc_company ?? null, 'title_web') ?: data_get($vc_company ?? null, 'trade_name') }}</title>

    <link href="https://fonts.googleapis.com/css?family=Open+Sans:300,400,600,700,800|Shadows+Into+Light" rel="stylesheet" type="text/css">
    <link rel="preconnect" href="https://fonts.gstatic.com">
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;500;600&display=swap" rel="stylesheet">

    <link rel="stylesheet" href="{{ asset('porto-light/vendor/bootstrap/css/bootstrap.css') }}" />
    <link rel="stylesheet" href="{{ asset('porto-light/vendor/animate/animate.css') }}" />
    <link rel="stylesheet" href="{{ asset('porto-light/vendor/font-awesome/css/fontawesome-all.min.css') }}" />
    <link rel="stylesheet" href="{{ asset('porto-light/css/theme.css') }}" />
    <link rel="stylesheet" href="{{ asset('css/auth.css') }}" />
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/limonte-sweetalert2/7.26.29/sweetalert2.min.css" />
    
    {{-- Incluir CSS del tema seleccionado --}}
    @if(isset($selectedSkin) && $selectedSkin)
        @if((!$selectedSkin->is_system || Storage::disk('public')->exists('skins/' . $selectedSkin->filename)))
{{-- ########## INICIO MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE --}}
            <link rel="stylesheet" href="{{ tenant_skin_url($selectedSkin) }}" />
{{-- ######### FIN MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE --}}
        @endif
    @else
        {{-- CSS por defecto si no hay tema seleccionado --}}
        @if(Storage::disk('public')->exists('skins/default.css'))
{{-- ########## INICIO MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE --}}
            <link rel="stylesheet" href="{{ tenant_asset('storage/skins/default.css') }}" />
{{-- ######### FIN MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE --}}
        @endif
    @endif
    
    @if (file_exists(public_path('theme/custom_styles.css')))
        <link rel="stylesheet" href="{{ asset('theme/custom_styles.css') }}" />
    @endif

    {{-- Iconografía Tabler sobre las clases .fa-* existentes --}}
    <link rel="stylesheet" href="{{ asset('porto-light/css/icons-tabler.css') }}?v={{ filemtime(public_path('porto-light/css/icons-tabler.css')) }}" />

    {{-- Capa móvil global: siempre al final para ganar la cascada --}}
    <link rel="stylesheet" href="{{ asset('porto-light/css/mobile.css') }}?v={{ filemtime(public_path('porto-light/css/mobile.css')) }}" />

    {{-- Aplicar colores de tema dinámicamente --}}
    @if(isset($themeColors) && $themeColors)
        <!-- Debug: Tema aplicado: {{ $selectedTheme ?? 'none' }} -->
        <style>
            :root {
                @foreach($themeColors as $property => $value)
                    {{ $property }}: {!! $value !!};
                @endforeach
            }
        </style>
    @endif

    {{-- @if (file_exists(public_path('theme/background/bkg_store.jpeg')))
        <style>
            .app{
                background: url('{{ asset('theme/background/bkg_store.jpeg') }}') center center / cover;
            }
        </style>
    @else
        <style>
            .app{
                background: url('{{ asset('porto-light/background/bkg_store.jpeg') }}') center center / cover;
            }
        </style>
    @endif --}}

    @stack('styles')
</head>

<body>

    <div class="app">
        @yield('content')
    </div>

    @stack('scripts')
    <!-- <script src="//code.tidio.co/1vliqewz9v7tfosw5wxiktpkgblrws5w.js"></script> -->
</body>

</html>
