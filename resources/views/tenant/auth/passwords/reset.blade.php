@extends('tenant.layouts.auth')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/tenant-login.css') }}?v={{ filemtime(public_path('css/tenant-login.css')) }}">
@endpush

@section('content')
<section class="auth auth__form-{{ $login->position_form ?? 'right' }}">
    @include('tenant.auth.partials.side_left')
    <article class="auth__form tenant-login">
        <form class="login-recovery" id="loginform" method="POST" action="{{ route('password.update', [], false) }}">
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
                    <b>Restablecer contraseña</b>
                </h1>
                <p>Crea y confirma una nueva contraseña para<br><strong>{{ $email ?? old('email') }}</strong></p>
            </div>

            <input type="hidden" name="token" value="{{ $token }}">
            <input type="hidden" name="email" value="{{ $email ?? old('email') }}">

            <div class="login-fields">
                @error('email')
                    <div class="invalid-feedback d-block" role="alert">{{ $message }}</div>
                @enderror
                @error('token')
                    <div class="invalid-feedback d-block" role="alert">{{ $message }}</div>
                @enderror

                @include('tenant.auth.partials.password_field', [
                    'id' => 'password',
                    'name' => 'password',
                    'label' => 'Nueva contraseña',
                    'placeholder' => 'Ingresa tu nueva contraseña',
                    'autocomplete' => 'new-password',
                    'autofocus' => true,
                ])
                @include('tenant.auth.partials.password_field', [
                    'id' => 'password-confirm',
                    'name' => 'password_confirmation',
                    'label' => 'Confirmar contraseña',
                    'placeholder' => 'Repite tu nueva contraseña',
                    'autocomplete' => 'new-password',
                ])

                <button type="submit" class="login-submit">
                    Restablecer contraseña
                    <svg aria-hidden="true" viewBox="0 0 24 24">
                        <path d="M4 12h16m-7-7 7 7-7 7"/>
                    </svg>
                </button>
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
