@php
    if (request()->is('live-app') && request()->attributes->get('sabPwaModule')?->prepare($__env, request(), false, false, 'mobile')) {
        return;
    }
@endphp
{{-- añadido assets de laravel --}}
<!doctype html>
<html>
    <head>
        <meta charset=UTF-8>
        <meta name=viewport
            content="width=device-width,initial-scale=1,maximum-scale=1,minimum-scale=1,user-scalable=no,viewport-fit=cover">
        <meta name=apple-mobile-web-app-capable content=yes>
        <meta name=apple-mobile-web-app-status-bar-style content=black-translucent>
        <meta name=theme-color content=#2196f3>
        <meta http-equiv=Content-Security-Policy
            content="default-src * 'self' {{ url('/') }} 'unsafe-inline' 'unsafe-eval' data: gap:">
        <title>FacturaloPeru APP</title>
        <link href="{{ asset('liveapp/assets/styles.css') }}" rel=stylesheet>
    </head>
    <body>
        @if (is_file(public_path('cordova.js')))
            <script src=cordova.js></script>
        @endif
        <div id=app></div>
        <script src="{{ asset('liveapp\assets\cd174bd79d34f661ab10.main.js') }}"></script>
    </body>
</html>
