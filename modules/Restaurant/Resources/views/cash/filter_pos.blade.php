@extends('tenant.layouts.app')

@section('content')

    <tenant-restaurant-cash-filter-pos class="tenant-table-card table-icon--cash-register" :configuration="{{\App\Models\Tenant\Configuration::AvailableReportSeller()}}" :type-user="{{json_encode(Auth::user()->type)}}"  ></tenant-restaurant-cash-filter-pos>

@endsection
