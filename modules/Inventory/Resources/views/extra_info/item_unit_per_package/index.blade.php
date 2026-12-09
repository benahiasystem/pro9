@extends('tenant.layouts.app')

@section('content')
    <tenant-inventory-item-units-per-package-index class="tenant-table-card table-icon--box-multiple"
        :configuration="{{\App\Models\Tenant\Configuration::getPublicConfig()}}"
    ></tenant-inventory-item-units-per-package-index>

@endsection
