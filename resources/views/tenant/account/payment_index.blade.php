{{-- ######## INICIO MIGRACIÓN MONEDA VENEZUELA ######## --}}
@extends('tenant.layouts.app')

@section('content')
    <tenant-account-payment-index :can-configure="{{ in_array('account_users_settings', $vc_module_levels ?? []) ? 'true' : 'false' }}"></tenant-account-payment-index>
@endsection

{{-- ######## FIN MIGRACIÓN MONEDA VENEZUELA ######## --}}
