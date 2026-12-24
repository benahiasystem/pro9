<label for="{{ $id }}">{{ $label }}</label>
<div class="login-input">
    <input type="password" id="{{ $id }}" name="{{ $name }}" class="form-control login-password"
           placeholder="{{ $placeholder }}" autocomplete="{{ $autocomplete }}"
           @required($autocomplete === 'new-password') @if ($autofocus ?? false) autofocus @endif
           @error($name) aria-invalid="true" aria-describedby="{{ $id }}-error" @enderror>
    <svg aria-hidden="true" viewBox="0 0 24 24">
        <rect x="4.5" y="10" width="15" height="11" rx="2.5"/>
        <path d="M7.5 10V7a4.5 4.5 0 0 1 9 0v3M12 15v2"/>
    </svg>
    <button type="button" class="login-eye" id="{{ $id === 'password' ? 'btnEye' : 'btnEyeConfirm' }}"
            aria-label="{{ $name === 'password_confirmation' ? 'Mostrar confirmación de contraseña' : 'Mostrar contraseña' }}"
            aria-controls="{{ $id }}" aria-pressed="false">
        <svg aria-hidden="true" viewBox="0 0 24 24">
            <path d="M1.5 12Q12-4 22.5 12Q12 28 1.5 12Z"/>
            <circle cx="12" cy="12" r="3"/>
            <path class="login-eye-slash" d="M3 3L21 21"/>
        </svg>
    </button>
</div>
@error($name)
    <div id="{{ $id }}-error" class="invalid-feedback d-block" role="alert">{{ $message }}</div>
@enderror

@once
    @push('scripts')
        <script>
            document.querySelectorAll('.tenant-login .login-eye').forEach(button => {
                const input = document.getElementById(button.getAttribute('aria-controls'));
                button.addEventListener('click', () => {
                    const show = input.type === 'password';
                    input.type = show ? 'text' : 'password';
                    button.setAttribute('aria-pressed', String(show));
                });
            });
        </script>
    @endpush
@endonce
