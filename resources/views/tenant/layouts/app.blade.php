@php
    $path = explode('/', request()->path());
    $path[1] = $path[1] ?? '';
    $path[2] = $path[2] ?? '';
    $path[0] = ($path[0] === '') ? 'documents' : $path[0];
    $visual->sidebar_theme = property_exists($visual, 'sidebar_theme') ? $visual->sidebar_theme : '';
    $visual->sidebar_margin = property_exists($visual, 'sidebar_margin') ? (bool)$visual->sidebar_margin : true;
    $sidebar_mode = isset($vc_compact_sidebar) ? ($vc_compact_sidebar->sidebar_mode ?? 'light') : 'light';
    $compactSidebar = $vc_compact_sidebar->compact_sidebar == true
    || $path[0] === 'pos'
    || $path[0] === 'pos' && $path[1] === 'fast'
    || $path[0] === 'documents' && $path[1] === 'create';
    $invoiceScreen = ($path[0] === 'documents' && $path[1] === 'create'
    || $path[0] === 'documents' && $path[1] === 'note'
    || $path[0] === 'quotations' && $path[1] === 'create'
    || $path[0] === 'sale-opportunities' && $path[1] === 'create'
    || $path[0] === 'order-notes' && $path[1] === 'create'
    || $path[0] === 'sale-notes' && $path[1] === 'create'
    || $path[0] === 'purchase-quotations' && $path[1] === 'create'
    || $path[0] === 'purchase-orders' && $path[1] === 'create'
    || $path[0] === 'dispatches' && $path[1] === 'create'
    || $path[0] === 'purchases' && $path[1] === 'create');
    $sabModule = request()->attributes->get('sabPwaModule');
    if ($sabModule && $sabModule->prepare($__env, request(), $compactSidebar, $invoiceScreen)) {
        return;
    }
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="tenant-app-layout fixed no-mobile-device custom-scroll
        sidebar-white sidebar-light {{ $sidebar_mode === 'dark' ? 'sidebarMode-dark' : 'sidebarMode-light' }}
        {{ $visual->sidebar_margin ? 'sidebar-left-floating' : 'sidebar-left-fixed' }}
        {{ $compactSidebar ? 'sidebar-left-collapsed' : '' }}
        {{-- header-{{$visual->navbar ?? 'fixed'}} --}}
        {{-- {{$visual->header == 'dark' ? 'header-dark' : ''}} --}}
        {{-- {{$visual->sidebars == 'dark' ? '' : 'sidebar-light'}} --}}
        {{$visual->bg == 'dark' ? 'dark' : ''}}
        {{ $invoiceScreen ? 'newinvoice' : '' }}
        {{ $path[0] === 'home' ? 'page-home' : '' }}
        ">

<head>
    @if(auth()->check())
        <meta name="sab-levels" content="{{ auth()->user()->levels->pluck('value')->implode(' ') }}">
    @endif
    @if(auth()->user()?->searchModule('configuration') && auth()->user()->searchLevel('configuration_company'))
        <meta name="sab-payment-links" content="enabled">
    @endif
    <meta name="sab-price-display-decimals" content="{{ \App\Models\Tenant\Configuration::first()?->priceDisplayDecimals() ?? 2 }}">
    {{-- ######## INICIO MONEDA DOCUMENTAL DE VENTAS ######## --}}
    <script>window.salesDocumentsVes = @json(\App\Services\SalesDocumentCurrency::usesBolivars());</script>
    {{-- ######## FIN MONEDA DOCUMENTAL DE VENTAS ######## --}}
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $vc_company->title_web ?: $vc_company->trade_name }}</title>
    <meta name="googlebot" content="noindex">
    <meta name="robots" content="noindex">

    <script>
        window.vc_visual = window.vc_visual || {};
        window.vc_visual.sidebar_theme = @json($visual->sidebar_theme);
        window.vc_visual.black_theme = @json((property_exists($visual, 'black_theme') && $visual->black_theme) ? $visual->black_theme : null);
        {{-- El skin activo decide qué paleta (clara o black) puede aplicarse en runtime --}}
        window.vc_visual.active_skin = @json($vc_compact_sidebar->skin->filename ?? null);
    </script>

    <meta name="sab-outstanding-user" content="{{ auth()->id() }}">
    @if($sabModule?->reusable && is_file(public_path('build/sab-module-styles.json')))
        <script id="sab-module-styles" type="application/json">{!! file_get_contents(public_path('build/sab-module-styles.json')) !!}</script>
    @endif
    @include('tenant.layouts.partials.vite')

    <link rel="preconnect" href="https://fonts.gstatic.com">
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;500;700&display=swap" rel="stylesheet">

    {{-- <link rel="stylesheet" href="{{ asset('porto-light/vendor/bootstrap/css/bootstrap.css') }}" /> --}}
    <link rel="stylesheet" href="{{ asset('porto-light/vendor/animate/animate.css') }}" />
    <link rel="stylesheet" href="{{ asset('porto-light/vendor/font-awesome/5.11/css/all.min.css') }}" />
    <link rel="stylesheet" href="{{ asset('porto-light/vendor/meteocons/css/meteocons.css') }}" />
    <link rel="stylesheet" href="{{ asset('porto-light/vendor/select2/css/select2.css') }}" />
    <link rel="stylesheet" href="{{ asset('porto-light/vendor/select2-bootstrap-theme/select2-bootstrap.min.css') }}" />
    <link rel="stylesheet" href="{{ asset('porto-light/vendor/datatables/media/css/dataTables.bootstrap4.css') }}" />
    <link rel="stylesheet"
        href="https://cdnjs.cloudflare.com/ajax/libs/limonte-sweetalert2/7.26.29/sweetalert2.min.css" />
    <link rel="stylesheet" href="{{asset('porto-light/vendor/bootstrap-datepicker/css/bootstrap-datepicker3.css')}}" />

    <link rel="stylesheet" href="{{asset('porto-light/vendor/jquery-ui/jquery-ui.css')}}" />
    <link rel="stylesheet" href="{{asset('porto-light/vendor/jquery-ui/jquery-ui.theme.css')}}" />
    <link rel="stylesheet" href="{{asset('porto-light/vendor/select2/css/select2.css')}}" />
    <link rel="stylesheet" href="{{asset('porto-light/vendor/select2-bootstrap-theme/select2-bootstrap.min.css')}}" />

    <link href="{{ asset('porto-light/vendor/bootstrap-timepicker/css/bootstrap-timepicker.css') }}" rel="stylesheet">
    <link href="{{ asset('porto-light/vendor/bootstrap-daterangepicker/daterangepicker.css') }}" rel="stylesheet">

    <link rel="stylesheet" href="{{asset('porto-light/vendor/bootstrap-timepicker/css/bootstrap-timepicker.css')}}" />

    <link rel="stylesheet" href="{{asset('porto-light/vendor/jquery-loading/dist/jquery.loading.css')}}" />

    <link rel="stylesheet" type="text/css" href="{{ asset('porto-light/master/style-switcher/style-switcher.css')}}">

    <link rel="stylesheet" href="{{ asset('porto-light/css/theme.css') }}" />
    <link rel="stylesheet" href="{{ asset('porto-light/css/custom.css') }}?v={{ filemtime(public_path('porto-light/css/custom.css')) }}" />

    @if (file_exists(public_path('theme/custom_styles.css')))
        <link rel="stylesheet" href="{{ asset('theme/custom_styles.css') }}" />
    @endif

    @if($vc_compact_sidebar->skin)
        @if (file_exists(storage_path('app/public/skins/' . $vc_compact_sidebar->skin->filename)))
            <link rel="stylesheet" href="{{ asset('storage/skins/' . $vc_compact_sidebar->skin->filename) }}?v={{ filemtime(storage_path('app/public/skins/' . $vc_compact_sidebar->skin->filename)) }}" />
        @endif
    @endif

    {{-- Iconografía Tabler sobre las clases .fa-* existentes --}}
    <link rel="stylesheet" href="{{ asset('porto-light/css/icons-tabler.css') }}?v={{ filemtime(public_path('porto-light/css/icons-tabler.css')) }}" />

    {{-- Capa móvil global: siempre al final para ganar la cascada --}}
    <link rel="stylesheet" href="{{ asset('porto-light/css/mobile.css') }}?v={{ filemtime(public_path('porto-light/css/mobile.css')) }}" />


    @stack('styles')


    <script src="{{ asset('porto-light/vendor/modernizr/modernizr.js') }}"></script>

    <style>
        body {
            opacity: 0;
            transition: opacity 0.5s ease-in-out;
            transition: overflow 0.3s;
        }

        body.visible {
            opacity: 1;
        }

        .descarga {
            color: black;
            padding: 5px;
        }

        .el-checkbox__label {
            font-size: 13px;
        }

        .center-el-checkbox {
            display: flex;
            align-items: center;
        }

        .center-el-checkbox .el-checkbox {
            margin-bottom: 0
        }

        .logo-light {
            display: block;
        }

        .logo-dark {
            display: none;
        }

        html.dark .logo-light {
            display: var(--show-light-logo, none);
        }

        html.dark .logo-dark {
            display: var(--show-dark-logo, block);
        }
    </style>

    @if ($vc_company->favicon)
        <link rel="shortcut icon" type="image/png" href="{{ asset($vc_company->favicon) }}" />
    @endif

    @php
        // Cada skin tiene su propio sistema de paletas y son EXCLUYENTES:
        // los skins claros usan themes.json (#theme-styles) y el skin black usa
        // black-themes.json (#black-theme-styles). Inyectar ambas mezcla los
        // colores del skin anterior con el actual (p. ej. un tema verde "forest"
        // pisando --primary-color encima del skin black).
        $themeInlineCss = '';
        $blackThemeInlineCss = '';

        $activeSkin = strtolower($vc_compact_sidebar->skin->filename ?? '');
        $isBlackSkin = strpos($activeSkin, 'black') !== false;

        if (!$isBlackSkin) {
            $themeKey = $visual->sidebar_theme ?: 'white';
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

</head>

<body class="pr-0"
    data-tenant="true"
    data-company-title="{{ $vc_company->title_web ?: $vc_company->trade_name }}">
    @include('tenant.layouts.partials.outdoor_mode')
    <section class="body">
        <!-- start: header -->
        {{-- @include('tenant.layouts.partials.header') --}}
        <!-- end: header -->
        <div class="inner-wrapper">
            <!-- start: sidebar -->
            @include('tenant.layouts.partials.sidebar')
            <!-- end: sidebar -->
            <section role="main" class="content-body" id="main-wrapper">
                @include('tenant.layouts.partials.header')
                @if($sabModule?->reusable)
                    <sab-pwa-outlet layout="{{ $sabModule->layout }}" welcome="{{ $sabModule->welcome }}">@yield('content')</sab-pwa-outlet>
                @else
                    @yield('content')
                @endif
                @include('tenant.layouts.partials.sidebar_styles')
                {{-- @include('tenant.layouts.partials.sidebar_establishment') --}}

                @include('tenant.layouts.partials.check_last_password_update')

                <tenant-help-drawer></tenant-help-drawer>
                <tenant-global-help-button></tenant-global-help-button>

            </section>

            @yield('package-contents')
        </div>
    </section>
    @if($show_ws)
        @if(strlen($phone_whatsapp) > 0)
            <a class='ws-flotante d-flex align-items-center justify-content-center' href='https://wa.me/{{$phone_whatsapp}}'
                target="BLANK"
                style="font-size: 45px; color: #fff !important; background-color: #0074ff; text-decoration: none; border-radius: 30% !important;">
                <i class="fab fa-whatsapp"></i>
            </a>
        @endif
    @endif

    <div id="mozo-access-modal-root"></div>

    <!-- Vendor -->
    <script src="{{ asset('porto-light/vendor/jquery/jquery.js')}}"></script>
    <script src="{{ asset('porto-light/vendor/jquery-browser-mobile/jquery.browser.mobile.js')}}"></script>
    <script src="{{ asset('porto-light/vendor/jquery-cookie/jquery-cookie.js')}}"></script>
    {{--
    <script src="{{ asset('porto-light/master/style-switcher/style.switcher.js')}}"></script> --}}
    <script src="{{ asset('porto-light/vendor/popper/umd/popper.min.js')}}"></script>
    {{-- <script src="{{ asset('porto-light/vendor/bootstrap/js/bootstrap.js')}}"></script> --}}
    {{--
    <script src="{{ asset('porto-light/vendor/common/common.js')}}"></script> --}}
    <script src="{{ asset('porto-light/vendor/nanoscroller/nanoscroller.js')}}"></script>
    <script src="{{ asset('porto-light/vendor/magnific-popup/jquery.magnific-popup.js')}}"></script>
    <script src="{{ asset('porto-light/vendor/jquery-placeholder/jquery-placeholder.js')}}"></script>
    {{-- El catálogo de POS usa controles Vue y gestos nativos. --}}
    @empty($posCatalogLayout)
        <script src="{{ asset('porto-light/vendor/select2/js/select2.js') }}"></script>
        <script src="{{ asset('porto-light/vendor/datatables/media/js/jquery.dataTables.min.js')}}"></script>
        <script src="{{ asset('porto-light/vendor/datatables/media/js/dataTables.bootstrap4.min.js')}}"></script>

        {{-- Specific Page Vendor --}}
        <script src="{{asset('porto-light/vendor/jquery-ui/jquery-ui.js')}}"></script>
        <script src="{{asset('porto-light/vendor/jqueryui-touch-punch/jqueryui-touch-punch.js')}}"></script>
    @endempty
    <!--<script src="{{asset('porto-light/vendor/select2/js/select2.js')}}"></script>-->

    <script src="{{asset('porto-light/vendor/jquery-loading/dist/jquery.loading.js')}}"></script>

    <!--<script src="assets/vendor/select2/js/select2.js"></script>-->
    {{--
    <script src="{{asset('porto-light/vendor/bootstrap-multiselect/bootstrap-multiselect.js')}}"></script>--}}

    <!-- Moment -->
    {{--
    <script src="{{ asset('porto-light/vendor/moment/moment.js') }}"></script>--}}

    <!-- DatePicker -->
    {{--
    <script src="{{asset('porto-light/vendor/bootstrap-datepicker/js/bootstrap-datepicker.js')}}"></script>--}}

    <!-- Date range Plugin JavaScript -->
    {{--
    <script src="{{ asset('porto-light/vendor/bootstrap-timepicker/bootstrap-timepicker.js') }}"></script>--}}
    {{--
    <script src="{{ asset('porto-light/vendor/bootstrap-daterangepicker/daterangepicker.js') }}"></script>--}}

    <!-- Theme Initialization Files -->
    {{--
    <script src="{{asset('porto-light/js/theme.init.js')}}"></script> --}}

    {{--
    <script src="https://cdn.datatables.net/1.10.19/js/jquery.dataTables.min.js"></script>--}}
    {{--
    <script src="https://cdn.datatables.net/1.10.19/js/dataTables.bootstrap4.min.js"></script>--}}

    @stack('scripts')

    {{-- <script src="{{ asset('js/vendor.js') }}"></script> --}}
    <!-- Theme Base, Components and Settings -->
    <script src="{{ asset('porto-light/js/theme.js') }}?v={{ filemtime(public_path('porto-light/js/theme.js')) }}"></script>

    <!-- Theme Custom -->
    <script src="{{asset('porto-light/js/custom.js')}}?v={{ filemtime(public_path('porto-light/js/custom.js')) }}"></script>
    <script src="{{asset('porto-light/js/jquery.xml2json.js')}}"></script>

    <script>

        function parseXMLToJSON(source) {
            let transform = $.xml2json(source);
            return transform
        }

        function openMozoApp() {
            window.open('{{ route("tenant.restaurant.mozo.directo") }}', '_blank');
        }

        function openBenahiaPosApp(token) {
            if (token && token.trim().length > 0) {
                localStorage.setItem('vendeya.token', token);
            }
            window.open('{{ route("tenant.restaurant.benahiapos", ["any" => "app"]) }}', '_blank');
        }

        function setMozoAccessNavActive(active) {
            const item = document.querySelector('[data-nav="mozo-access"]');
            if (!item) {
                return;
            }

            if (active) {
                item.classList.add('nav-active');
            } else {
                item.classList.remove('nav-active');
            }
        }
        window.setMozoAccessNavActive = setMozoAccessNavActive;

        function openMozoAccessModal() {
            if (window.$eventHub) {
                window.$eventHub.$emit('openMozoAccessModal');
            }
            setMozoAccessNavActive(true);
        }

        $(document).ready(function () {
            $('#dropdown-notifications').click(function (e) {
                $('#dropdown-notifications').toggleClass('showed');
                $('#dn-toggle').toggleClass('show');
                $('#dn-menu').toggleClass('show');
                e.stopPropagation();
            });
        });

        $(document).click(function () {
            $('#dropdown-notifications').removeClass('showed');
            $('#dn-toggle').removeClass('show');
            $('#dn-menu').removeClass('show');
        });

    </script>
    <!-- <script src="//code.tidio.co/1vliqewz9v7tfosw5wxiktpkgblrws5w.js"></script> -->
     @if(session('toast_warning'))
    <div id="app-toast" style="position:fixed;top:20px;left:50%;transform:translateX(-50%);z-index:99999;
        background:#fff8e1;border:1px solid #ffe082;color:#8a6d00;padding:12px 18px;border-radius:8px;
        box-shadow:0 4px 16px rgba(0,0,0,.15);font-family:-apple-system,'Segoe UI',Roboto,sans-serif;
        font-size:14px;max-width:90%;text-align:center;">
        {{ session('toast_warning') }}
    </div>
    <script>
        setTimeout(function () {
            var t = document.getElementById('app-toast');
            if (t) { t.style.transition = 'opacity .4s'; t.style.opacity = '0'; setTimeout(function(){ t.remove(); }, 400); }
        }, 6000);
    </script>
    @endif
</body>

</html>
