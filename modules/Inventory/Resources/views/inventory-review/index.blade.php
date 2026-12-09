@extends('tenant.layouts.app')

@section('content')

    <inventory-review-index class="tenant-table-card table-icon--checklist" :type-user="{{ json_encode(auth()->user()->type) }}"></inventory-review-index>

@endsection
