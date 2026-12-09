@extends('tenant.layouts.app')

@section('content')

    <tenant-inventory-mold-property class="tenant-table-card table-icon--adjustments-horizontal"
        :configuration="{{\App\Models\Tenant\Configuration::getPublicConfig()}}"
    ></tenant-inventory-mold-property>

@endsection
