<label for="email">Correo electrónico</label>
<div class="login-input">
    <input type="email" name="email" id="email" class="form-control" autocomplete="username"
           @required($required)
           placeholder="nombre@empresa.com" value="{{ old('email') }}" autofocus
           @error('email') aria-invalid="true" aria-describedby="email-error" @enderror>
    <svg aria-hidden="true" viewBox="0 0 24 24">
        <rect x="2" y="4.5" width="20" height="15" rx="3"/>
        <path d="m3 7 9 6 9-6"/>
    </svg>
</div>
@error('email')
    <div id="email-error" class="invalid-feedback d-block">{{ $message }}</div>
@enderror
