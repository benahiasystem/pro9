@extends('tenant.layouts.app')

@section('content')
    <tenant-whatsapp-bot-configuration class="table-icon--brand-whatsapp" :configuration='@json($configuration)'></tenant-whatsapp-bot-configuration>
@endsection
