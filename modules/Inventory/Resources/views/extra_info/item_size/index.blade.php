@extends('tenant.layouts.app')

@section('content')

    <tenant-inventory-size-property class="tenant-table-card table-icon--ruler"
        :configuration="{{\App\Models\Tenant\Configuration::getPublicConfig()}}"
    ></tenant-inventory-size-property>

@endsection
