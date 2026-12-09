@extends('tenant.layouts.app')

@section('content')

    <tenant-inventory-item-status class="tenant-table-card table-icon--tag"
        :configuration="{{\App\Models\Tenant\Configuration::getPublicConfig()}}"
    ></tenant-inventory-item-status>

@endsection
