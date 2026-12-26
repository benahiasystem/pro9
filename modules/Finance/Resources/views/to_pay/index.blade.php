@extends('tenant.layouts.app')

@section('content')

    <tenant-finance-to-pay-index :active-establishment-id="{{ (int) auth()->user()->establishment_id }}"></tenant-finance-to-pay-index>

@endsection