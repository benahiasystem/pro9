@extends('tenant.layouts.app')

@section('content')

    <tenant-finance-unpaid-index :active-establishment-id="{{ (int) auth()->user()->establishment_id }}" :initial-establishments="{{ $establishments->toJson() }}" :type-user="{{ json_encode(auth()->user()->type) }}" :configuration="{{ $configuration }}" ></tenant-finance-unpaid-index>

@endsection
