@inject('reportService', 'Modules\Report\Services\ReportService')
@php
    $ids = $params['user_id'] ?? [];
    if (is_string($ids)) $ids = str_starts_with(trim($ids), '[') ? json_decode($ids, true) : [$ids];
    if (!$ids && !empty($params['sellers'])) {
        $ids = is_array($params['sellers']) ? $params['sellers'] : json_decode($params['sellers'], true);
    }
    $labels = [];
    if (isset($params['date_start'], $params['date_end'])) {
        $labels['Período'] = implode(' al ', array_map(static fn($date)=>implode('/', array_reverse(explode('-', $date))),
            [$params['date_start'], $params['date_end']]));
    }
    if ($ids) {
        $role = ($params['user_type'] ?? null) === 'CREADOR' ? 'Registrado por' : 'Vendedor asignado';
        $labels[$role] = \App\Models\Tenant\User::whereIn('id', (array)$ids)->pluck('name')->implode(', ');
    }
    if (!empty($params['person_id'])) $labels['Cliente'] = $reportService->getPersonName($params['person_id']);
@endphp
@foreach($labels as $label => $value)
    @unless($ticket)<td data-type="s">@endunless
    <strong>{{ $label }}: </strong>{{ $value }}
    @if($ticket)<br>@else</td>@endif
@endforeach
