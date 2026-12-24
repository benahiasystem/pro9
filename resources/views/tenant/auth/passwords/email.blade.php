@extends('tenant.layouts.auth')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/tenant-login.css') }}?v={{ filemtime(public_path('css/tenant-login.css')) }}">
@endpush

@section('content')
<section class="auth auth__form-{{ $login->position_form ?? 'right' }}">
    @include('tenant.auth.partials.side_left')
    <article class="auth__form tenant-login">
        <form class="login-recovery" id="loginform" method="POST" action="{{ route('password.email', [], false) }}">
            @csrf
            @if ($login->show_logo_in_form && ($useLoginGlobal ? ($login->logo ?? false) : ($company->logo ?? false)))
                <div class="d-flex justify-content-center">
                    <div class="row form-logo-container">
                        @include('tenant.auth.partials.form_logo')
                    </div>
                </div>
            @endif

            <div class="text-center">
                <h1 class="auth__title {{ !$useLoginGlobal ? 'mt-0' : '' }}">
                    <span class="text-xs">{{ $company->trade_name }}</span><br>
                    <b>Recuperar contraseña</b>
                </h1>
                @unless (session('status'))
                    <p>Ingresa el correo de tu cuenta y te enviaremos un enlace para restablecer tu contraseña.</p>
                @endunless
            </div>

            <div class="login-fields">
                @if (session('status'))
                    <div class="alert alert-success" role="status">{{ session('status') }}</div>
                @else
                    @include('tenant.auth.partials.email_field', ['required' => true])
                    <button type="submit" class="login-submit">
                        Enviar enlace de recuperación
                        <svg aria-hidden="true" viewBox="0 0 24 24">
                            <path d="M4 12h16m-7-7 7 7-7 7"/>
                        </svg>
                    </button>
                @endif
                <div class="login-options">
                    <a href="{{ route('login', [], false) }}">
                        <svg aria-hidden="true" viewBox="0 0 24 24">
                            <path d="M20 12H4m7-7-7 7 7 7"/>
                        </svg>
                        Volver al inicio de sesión
                    </a>
                </div>
            </div>
            @include('tenant.auth.partials.socials')
        </form>
    </article>
</section>
@endsection
