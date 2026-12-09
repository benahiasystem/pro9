@extends('tenant.layouts.app')

@section('content')
    <tenant-documentary-actions class="tenant-table-card table-icon--list-check" :actions='@json($actions)'></tenant-documentary-actions>
@endsection
