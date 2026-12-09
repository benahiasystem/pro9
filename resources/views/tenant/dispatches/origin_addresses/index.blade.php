@extends('tenant.layouts.app')

@section('content')

    <tenant-origin_addresses-index class="tenant-table-card table-icon--route" :type-user="{{json_encode(Auth::user()->type)}}"></tenant-origin_addresses-index>

@endsection
