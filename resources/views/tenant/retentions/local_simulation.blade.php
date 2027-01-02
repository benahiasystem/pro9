@extends('tenant.layouts.app')

@section('content')
<div class="container-fluid">
    <div class="d-flex align-items-center justify-content-between mb-3">
        <div>
            <h2>Simulación local HKA</h2>
            <p class="text-muted mb-0">Tipos HKA 01–07. Usa datos sintéticos, valida los contratos locales y no envía solicitudes a HKA ni afecta documentos o saldos comerciales.</p>
        </div>
        <a class="btn btn-default" href="{{ url('/retentions') }}">Volver a retenciones</a>
    </div>

    @if (session('simulation_id'))
        <div class="alert alert-success">Simulación guardada. Folio local #{{ session('simulation_id') }}.</div>
    @endif
    @if ($errors->any())
        <div class="alert alert-danger"><ul class="mb-0">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif

    <div class="card mb-4"><div class="card-body">
        <form method="POST" action="{{ url('/retentions/local-simulation') }}">
            @csrf
            <input type="hidden" name="operation_key" value="{{ $operationKey }}">
            <div class="form-row">
                <div class="form-group col-md-4">
                    <label for="document_type_id">Documento HKA</label>
                    <select class="form-control" id="document_type_id" name="document_type_id" required>
                        <option value="01">01 · Factura</option>
                        <option value="02">02 · Nota de crédito</option>
                        <option value="03">03 · Nota de débito</option>
                        <option value="04">04 · Guía de despacho</option>
                        <option value="05">05 · Retención IVA a proveedor</option>
                        <option value="06">06 · Retención ISLR a proveedor</option>
                        <option value="07">07 · ARC</option>
                    </select>
                </div>
                <div class="form-group col-md-4">
                    <label for="scenario">Respuesta sintética</label>
                    <select class="form-control" id="scenario" name="scenario" required>
                        <option value="confirmed">Confirmado</option>
                        <option value="rejected">Rechazado</option>
                        <option value="uncertain">Incierto</option>
                    </select>
                </div>
            </div>
            <button class="btn btn-primary" type="submit">Validar y simular localmente</button>
        </form>
    </div></div>

    <h3>Resultados guardados en este tenant</h3>
    <div class="table-responsive"><table class="table table-bordered table-hover">
        <thead><tr><th>Fecha</th><th>Tipo</th><th>Número de documento QA</th><th>Respuesta</th><th>Control local</th><th>Ruta de contrato</th><th>Respuesta local</th><th>Payload sintético</th></tr></thead>
        <tbody>
        @forelse ($records as $record)
            <tr>
                <td>{{ optional($record->created_at)->format('d/m/Y H:i:s') }}</td>
                <td>{{ $record->document_type_id }}</td>
                <td>{{ $record->number }}</td>
                <td>{{ $record->status }}</td>
                <td>{{ $record->response['control_number'] ?? '—' }}</td>
                <td>{{ $record->response['endpoint'] ?? '' }}</td>
                <td>{{ $record->response['message'] ?? '' }}</td>
                <td><details><summary>Ver JSON</summary><pre class="mt-2">{{ json_encode($record->payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre></details></td>
            </tr>
        @empty
            <tr><td colspan="8">Aún no hay simulaciones locales guardadas.</td></tr>
        @endforelse
        </tbody>
    </table></div>
</div>
@endsection
