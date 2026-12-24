@extends('tenant.layouts.auth')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/tenant-login.css') }}?v={{ filemtime(public_path('css/tenant-login.css')) }}">
@endpush

@section('content')
<section class="auth auth__form-{{ $login->position_form }}">
    @include('tenant.auth.partials.side_left')
    <article class="auth__form tenant-login">
        <form method="POST" action="{{ route('login', [], false) }}">
            @csrf
            @if ($useLoginGlobal)
                @if (($login->logo ?? false) && $login->show_logo_in_form)
                    <div class="d-flex justify-content-center">
                        <div class="row form-logo-container">
                            @include('tenant.auth.partials.form_logo')
                        </div>
                    </div>
                @endif
            @else
                @if ($login->show_logo_in_form && ($company->logo ?? false))
                    <div class="d-flex justify-content-center">
                        <div class="row form-logo-container">
                            @include('tenant.auth.partials.form_logo')
                        </div>
                    </div>
                @endif
            @endif            
            <div class="text-center title-login-container">
                <h1 class="auth__title {{ !$useLoginGlobal ? 'mt-0' : '' }}"><span class="text-xs">Bienvenido a</span><br><b>{{ $company->trade_name }}</b></h1>
                <p class="auth__subtitle">Ingresa a tu cuenta</p>
                <p class="auth__subtitle__black d-none">
                    Ingrese su correo electrónico y contraseña a continuación para iniciar sesión en su cuenta.
                </p>
            </div>
            <div class="login-fields">
                @include('tenant.auth.partials.email_field', ['required' => false])

                @include('tenant.auth.partials.password_field', [
                    'id' => 'password',
                    'name' => 'password',
                    'label' => 'Contraseña',
                    'placeholder' => 'Ingresa tu contraseña',
                    'autocomplete' => 'current-password',
                ])

                <div class="login-options">
                    <label for="RememberMe">
                        <input name="remember" id="RememberMe" type="checkbox" @checked(old('remember'))>
                        Recordarme
                    </label>
                    <a href="{{ route('password.request', [], false) }}">¿Olvidaste tu contraseña?</a>
                </div>
                <button type="submit" class="login-submit">
                    Ingresar
                    <svg aria-hidden="true" viewBox="0 0 24 24">
                        <path d="M4 12h16m-7-7 7 7-7 7"/>
                    </svg>
                </button>
            </div>
            @include('tenant.auth.partials.socials')
        </form>
    </article>
</section>
@endsection
