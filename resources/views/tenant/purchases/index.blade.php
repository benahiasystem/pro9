@extends('tenant.layouts.app')

@section('content')

    <tenant-purchases-index class="tenant-document-list"
        :can-use-guides="{{ json_encode(\App\Services\Fiscal\DeliveryOrderInput::canAccess()) }}"
        :type-user="{{json_encode(Auth::user()->type)}}"
        :configuration="{{\App\Models\Tenant\Configuration::getPublicConfig()}}"
    ></tenant-purchases-index>

@endsection
