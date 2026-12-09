@extends('tenant.layouts.app')

@section('content')

    <tenant-inventory-item-product-family class="tenant-table-card table-icon--hierarchy"
        :configuration="{{\App\Models\Tenant\Configuration::getPublicConfig()}}"
    ></tenant-inventory-item-product-family>

@endsection
