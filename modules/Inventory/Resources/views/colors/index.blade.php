@extends('tenant.layouts.app')

@section('content')

    <tenant-inventory-color-index class="tenant-table-card table-icon--palette"
        :configuration="{{\App\Models\Tenant\Configuration::getPublicConfig()}}"
    ></tenant-inventory-color-index>

@endsection
