{{-- ######## INICIO MODALIDAD DE EMISIÓN FISCAL ######## --}}
@extends($posLayout ?? 'tenant.layouts.app', ['posCatalogLayout' => true])

@push('styles')
    @php($posVite = app(\Illuminate\Foundation\Vite::class))
    @unless ($posVite->isRunningHot())
        <link rel="modulepreload" crossorigin href="{{ $posVite->asset('resources/js/views/tenant/pos/index.vue') }}">
    @endunless
    <link rel="stylesheet" href="{{ asset('css/pos.css') }}?v={{ filemtime(public_path('css/pos.css')) }}"/>
@endpush

@section('content')
    <!--<div class="row">
    <div class="col text-center">
      <a target="_blank" href="pos_full" class="btn btn-primary"> <i class="fas fa-arrows-alt"></i> Pantalla completa</a></a>
    </div>
  </div>-->

    <tenant-pos-index
        :configuration2="{{\App\Models\Tenant\Configuration::getPublicConfig()}}"
        :configuration="{{ $configuration}}"
        :company-environment="{{ json_encode($company_environment) }}"
      :business-turns="{{ $business_turns }}"
      :type-user="{{json_encode(Auth::user()->type)}}"
      :is-print="{{json_encode($configuration->auto_print)}}">
    </tenant-pos-index>
@endsection
{{-- ######## FIN MODALIDAD DE EMISIÓN FISCAL ######## --}}
