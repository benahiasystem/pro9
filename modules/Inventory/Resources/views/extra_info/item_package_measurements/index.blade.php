@extends('tenant.layouts.app')

@section('content')

    <tenant-inventory-item-package-measurements class="tenant-table-card table-icon--box-padding"
        :configuration="{{\App\Models\Tenant\Configuration::getPublicConfig()}}"
    ></tenant-inventory-item-package-measurements>

@endsection
