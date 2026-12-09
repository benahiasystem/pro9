@extends('tenant.layouts.app')

@section('content')

    <tenant-restaurant-cash-index class="tenant-table-card table-icon--cash-register" :type-user="{{json_encode(Auth::user()->type)}}"  ></tenant-restaurant-cash-index>

@endsection
