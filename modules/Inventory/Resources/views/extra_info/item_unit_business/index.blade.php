@extends('tenant.layouts.app')

@section('content')

    <tenant-inventory-item-units-business class="tenant-table-card table-icon--building"
        :configuration="{{\App\Models\Tenant\Configuration::getPublicConfig()}}"
    ></tenant-inventory-item-units-business>

@endsection
