@extends('tenant.layouts.app')

@section('content')
    <div class="page-header"><h2>Inicio</h2></div>
    <section class="container-fluid py-4" aria-labelledby="seller-greeting">
        <h3 id="seller-greeting" class="mb-2">Hola, {{ auth()->user()->name }}</h3>
        @if($canCash)
            <p class="mb-4">Mi caja
                <span class="badge {{ $open ? 'bg-success' : 'bg-secondary' }}">{{ $open ? 'Abierta' : 'Cerrada' }}</span>
            </p>
        @endif
        <div class="row g-3">
            @foreach($actions as $action)
                <div class="col-12 col-md-4">
                    <a href="{{ $action['url'] }}" class="card h-100 shadow-sm text-decoration-none border">
                        <div class="card-body p-4">
                            <i aria-hidden="true" class="fas fa-{{ $action['icon'] }} text-primary fs-3"></i>
                            <h4 class="mt-3 mb-2">{{ $action['title'] }}</h4>
                            <span class="text-muted">{{ $action['description'] }}</span>
                        </div>
                    </a>
                </div>
            @endforeach
        </div>
        @if($needsCash)
            <p class="alert alert-info mt-3">Para vender necesita una caja abierta. Solicite al administrador el acceso a su caja.</p>
        @elseif(!$actions)
            <p class="alert alert-info mt-3">Solicite al administrador acceso a caja, punto de venta o notas de venta.</p>
        @endif
    </section>
@endsection
