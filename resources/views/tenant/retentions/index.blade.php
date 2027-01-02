@extends('tenant.layouts.app')

@section('content')

    @if (request()->getHost() === 'benahia.localhost' && auth()->user() && auth()->user()->type === 'admin')
        <div class="mb-3"><a class="btn btn-default" href="{{ url('/retentions/local-simulation') }}">Simulación local HKA 01–07</a></div>
    @endif

    <tenant-retentions-index></tenant-retentions-index>

@endsection
