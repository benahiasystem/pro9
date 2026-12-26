<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="sidebar-light sidebar-left-big-icons">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="googlebot" content="noindex">
    <meta name="robots" content="noindex">

    <!-- CSRF Token -->
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <title>Facturación Electrónica</title>

    <script src="{{ asset('porto-light/vendor/jquery/jquery.js') }}"></script>

    @include('tenant.layouts.partials.vite')

    <!-- Styles -->
    <link href="https://fonts.googleapis.com/css?family=Open+Sans:300,400,600,700,800|Shadows+Into+Light" rel="stylesheet" type="text/css">

    {{-- <link rel="stylesheet" href="{{ asset('porto-light/vendor/bootstrap/css/bootstrap.css') }}" /> --}}
    <link rel="stylesheet" href="{{ asset('porto-light/vendor/animate/animate.css') }}" />
    <link rel="stylesheet" href="{{ asset('porto-light/vendor/font-awesome/css/fontawesome-all.min.css') }}" />
    <link rel="stylesheet" href="{{ asset('porto-light/css/theme.css') }}" />
    <link rel="stylesheet" href="{{ asset('porto-light/css/custom.css') }}" />
    @if (file_exists(public_path('theme/theme.css')))
        <link rel="stylesheet" href="{{ asset('theme/theme.css') }}" />
    @endif

    <link rel="stylesheet" href="{{asset('porto-light/vendor/jquery-loading/dist/jquery.loading.css')}}" />

    @if (file_exists(public_path('theme/custom_styles.css')))
        <link rel="stylesheet" href="{{ asset('theme/custom_styles.css') }}" />
    @endif



    <style>
        html{
            background-color: #fff;
        }

        .body-web {
            height: 100%;
            background-color: #fff;
        }
        #main-wrapper {
            height: 100%;
        }
        /* Las pestañas recortan los márgenes negativos de la cuadrícula. */
        .invoice .el-tab-pane > .row {
            margin-inline: 0;
        }
    </style>
</head>
<body class="body-web">
    <div id="main-wrapper">
        <div class="row">
            <div class="col-md-12">
                @yield('content')
            </div>
        </div>
    </div>

    {{--@stack('scripts')--}}

    @yield('content-mercadopago')

</body>
</html>
