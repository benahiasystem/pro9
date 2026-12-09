@extends('tenant.layouts.app')

@section('content')

    <tenant-inventory-mold-cavities class="tenant-table-card table-icon--grid-dots"
        :configuration="{{\App\Models\Tenant\Configuration::getPublicConfig()}}"
    ></tenant-inventory-mold-cavities>

@endsection
