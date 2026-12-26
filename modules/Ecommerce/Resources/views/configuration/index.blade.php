@extends('tenant.layouts.app')

@section('content')
<div class="page-header pr-0">
    <h2><a href="/ecommerce/configuration">
    <i class="fas fa-cogs"></i>
    </a></h2>
    <ol class="breadcrumbs">
        <li class="active"><span> Configuración </span></li>
    </ol>
</div>
<div class="row tab-content-default row-new bg-transparent mt-1 row-mx-0" style="background: transparent !important;">
    <tenant-ecommerce-configuration-info></tenant-ecommerce-configuration-info>

</div>
@endsection

