@extends('tenant.layouts.app')

@section('content')
    <tenant-documentary-documents class="tenant-table-card table-icon--files" :documents='@json($documents)'></tenant-documentary-documents>
@endsection
