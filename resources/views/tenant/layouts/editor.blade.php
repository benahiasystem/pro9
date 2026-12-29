@php
    if (request()->is('item-editor-tag') && request()->attributes->get('sabPwaModule')?->prepare($__env, request(), false, false, 'editor')) {
        return;
    }
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="sidebar-light sidebar-left-big-icons">
<head>
    <meta name="sab-price-display-decimals" content="{{ \App\Models\Tenant\Configuration::first()?->priceDisplayDecimals() ?? 2 }}">
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no, viewport-fit=cover">

    <!-- CSRF Token -->
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <script src="https://cdnjs.cloudflare.com/ajax/libs/html2canvas/1.4.1/html2canvas.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jsbarcode/3.11.5/JsBarcode.all.min.js"></script>
{{--    <title>{{ config('app.name', 'Facturación Electrónica') }}</title>--}}
    <title>Editor de etiquetas</title>
    <!-- Scripts -->

    <!-- Fonts -->
    {{--<link rel="dns-prefetch" href="https://fonts.gstatic.com">--}}
    {{--<link href="https://fonts.googleapis.com/css?family=Nunito" rel="stylesheet" type="text/css">--}}

    @include('tenant.layouts.partials.vite')

    <!-- Styles -->
    {{--<link rel="stylesheet" href="https://cdn.datatables.net/1.10.19/css/dataTables.bootstrap4.min.css" />--}}
    {{--<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/limonte-sweetalert2/7.26.29/sweetalert2.min.css" />--}}
{{--    <link rel="stylesheet" href="{{asset('porto-light/vendor/bootstrap-datepicker/css/bootstrap-datepicker3.css')}}" />--}}

    <!-- Specific Page Vendor CSS -->
    {{--<link rel="stylesheet" href="{{asset('porto-light/vendor/jquery-ui/jquery-ui.css')}}" />--}}
    {{--<link rel="stylesheet" href="{{asset('porto-light/vendor/jquery-ui/jquery-ui.theme.css')}}" />--}}
    {{--<link rel="stylesheet" href="{{asset('porto-light/vendor/select2/css/select2.css')}}" />--}}
{{--    <link rel="stylesheet" href="{{asset('porto-light/vendor/select2-bootstrap-theme/select2-bootstrap.min.css')}}" />--}}

    <!-- Daterange picker plugins css -->
    {{--<link href="{{ asset('porto-light/vendor/bootstrap-timepicker/css/bootstrap-timepicker.css') }}" rel="stylesheet">--}}
    {{--<link href="{{ asset('porto-light/vendor/bootstrap-daterangepicker/daterangepicker.css') }}" rel="stylesheet">--}}

{{--    <link rel="stylesheet" href="{{asset('porto-light/vendor/bootstrap-timepicker/css/bootstrap-timepicker.css')}}" />--}}

    <link rel="stylesheet" href="{{asset('porto-light/vendor/jquery-loading/dist/jquery.loading.css')}}" />

    <link rel="stylesheet" href="{{ asset('porto-light/css/theme.css') }}" />
    <link rel="stylesheet" href="{{ asset('porto-light/css/custom.css') }}" />

    @if (file_exists(public_path('theme/custom_styles.css')))
      <link rel="stylesheet" href="{{ asset('theme/custom_styles.css') }}" />
    @endif

    @if(isset($vc_compact_sidebar) && $vc_compact_sidebar->skin)
      @if (file_exists(storage_path('app/public/skins/' . $vc_compact_sidebar->skin->filename)))
        <link rel="stylesheet" href="{{ asset('storage/skins/' . $vc_compact_sidebar->skin->filename) }}" />
      @endif
    @endif

    {{-- Iconografía Tabler sobre las clases .fa-* existentes --}}
    <link rel="stylesheet" href="{{ asset('porto-light/css/icons-tabler.css') }}?v={{ filemtime(public_path('porto-light/css/icons-tabler.css')) }}" />

    {{-- Capa móvil global: siempre al final para ganar la cascada --}}
    <link rel="stylesheet" href="{{ asset('porto-light/css/mobile.css') }}?v={{ filemtime(public_path('porto-light/css/mobile.css')) }}" />
    {{--@stack('styles')--}}

    @if(isset($visual))
        @php
            // Paletas excluyentes por skin (ver tenant/layouts/app.blade.php):
            // skins claros -> themes.json; skin black -> black-themes.json.
            $themeInlineCss = '';
            $blackThemeInlineCss = '';

            $activeSkin = strtolower($vc_compact_sidebar->skin->filename ?? '');
            $isBlackSkin = strpos($activeSkin, 'black') !== false;

            if (!$isBlackSkin) {
                $themeKey = (property_exists($visual, 'sidebar_theme') && $visual->sidebar_theme) ? $visual->sidebar_theme : 'white';
                $themesPath = public_path('json/themes/themes.json');
                if (is_file($themesPath)) {
                    $themesAll = json_decode(file_get_contents($themesPath), true) ?: [];
                    $colors = $themesAll[$themeKey] ?? $themesAll['white'] ?? null;
                    if (is_array($colors) && !isset($colors['--primary-color'])) {
                        $colors = $colors['default'] ?? $colors['light'] ?? $colors;
                    }
                    if (is_array($colors)) {
                        foreach ($colors as $var => $val) {
                            if (strpos($var, '--') === 0) {
                                $themeInlineCss .= $var . ':' . $val . ';';
                            }
                        }
                    }
                }
            } else {
                $blackThemeKey = (property_exists($visual, 'black_theme') && $visual->black_theme) ? $visual->black_theme : 'default';
                $blackThemesPath = public_path('json/themes/black-themes.json');
                if (is_file($blackThemesPath)) {
                    $blackAll = json_decode(file_get_contents($blackThemesPath), true) ?: [];
                    $blackColors = $blackAll[$blackThemeKey] ?? $blackAll['default'] ?? null;
                    if (is_array($blackColors)) {
                        foreach ($blackColors as $var => $val) {
                            if (strpos($var, '--') === 0) {
                                $blackThemeInlineCss .= $var . ':' . $val . ';';
                            }
                        }
                    }
                }
            }
        @endphp
        @if($themeInlineCss)
            <style id="theme-styles">:root{ {!! $themeInlineCss !!} }</style>
        @endif
        @if($blackThemeInlineCss)
            <style id="black-theme-styles">:root{ {!! $blackThemeInlineCss !!} }</style>
        @endif
    @endif

    {{--<script src="{{ asset('porto-light/vendor/modernizr/modernizr.js') }}"></script>--}}

</head>
  <style scope>@include('tenant.layouts.partials.page-editor')</style>
  
<body >
<div id="main-wrapper" class="pt-0">
    @yield('content')
</div>

    {{--@stack('scripts')--}}

    @yield('content-mercadopago')
    <!-- Theme Base, Components and Settings -->
    {{--<script src="{{asset('porto-light/js/theme.js')}}"></script>--}}
    <!-- Vendor -->
    <script src="{{ asset('porto-light/vendor/jquery/jquery.js')}}"></script>
</body>
</html>
