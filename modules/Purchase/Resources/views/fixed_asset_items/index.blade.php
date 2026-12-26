@extends('tenant.layouts.app')

@section('content')

    <tenant-fixed-asset-items-index
        type-user="{{ auth()->user()->type }}"
        :open-form="@json($openForm ?? false)"
        :initial-id="@json($recordId ?? null)"
    ></tenant-fixed-asset-items-index>

@endsection