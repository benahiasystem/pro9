@extends('tenant.layouts.app')

@section('content')
    <div class="card">
        <div class="card-body">
            <h2>Cargos y descuentos</h2>
            <p>Tipos activos del catálogo fiscal. Esta consulta es de solo lectura.</p>
            <div class="table-responsive">
                <table class="table">
                    <thead>
                        <tr><th>Código</th><th>Tipo</th><th>Descripción</th><th>Aplicación</th><th>Afecta la base</th></tr>
                    </thead>
                    <tbody>
                        @forelse ($types as $type)
                            <tr>
                                <td>{{ $type->id }}</td>
                                <td>{{ $type->type === 'charge' ? 'Cargo' : 'Descuento' }}</td>
                                <td>{{ $type->description }}</td>
                                <td>{{ $type->level === 'global' ? 'Global' : 'Por producto' }}</td>
                                <td>{{ $type->base ? 'Sí' : 'No' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5">No hay tipos activos.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
@endsection
