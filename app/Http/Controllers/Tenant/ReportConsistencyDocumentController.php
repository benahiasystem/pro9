<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant\Document;
use App\Models\Tenant\Series;
use Illuminate\Http\Request;
use Carbon\Carbon;
use App\Traits\OfflineTrait;

class ReportConsistencyDocumentController extends Controller
{

    use OfflineTrait;

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index() {
        return view('tenant.reports.consistency-documents.index');
    }

    /**
     * Lists
     * @return \Illuminate\Http\Response
     */
    public function lists(Request $request) {
        $request->validate([
            'date_start' => 'nullable|array|size:2',
            'date_start.0' => 'required_with:date_start|date',
            'date_start.1' => 'required_with:date_start|date',
        ]);
        $documents = Document::query()->withoutEagerLoads()->whereTypeUser()->reorder();
        $branch = $request->attributes->get('sabReportBranch');
        if ($branch) {
            $documents->where('establishment_id', $branch);
        }
        $dates = [
            'min' => Carbon::parse((clone $documents)->min('created_at')),
            'max' => Carbon::parse((clone $documents)->max('created_at')),
        ];
        $range = $request->input('date_start') ?: [$dates['max']->copy()->subMonthNoOverflow(), $dates['max']];
        $startDay = Carbon::parse($range[0])->startOfDay();
        $afterLastDay = Carbon::parse($range[1])->startOfDay()->addDay();

        // Series::documents() depende de la sucursal y tipo de cada instancia.
        $key = static fn ($branchId, $type, $series) => implode('|', [$branchId, $type, $series ?? '']);
        $groups = $documents->where('created_at', '>=', $startDay)
            ->where('created_at', '<', $afterLastDay)
            ->orderBy('number')
            ->get(['establishment_id', 'document_type_id', 'series', 'number', 'state_type_id'])
            ->groupBy(fn ($doc) => $key($doc->establishment_id, $doc->document_type_id, $doc->series));

        return Series::query()
            ->when($branch, fn ($query) => $query->where('establishment_id', $branch))
            ->get(['number', 'establishment_id', 'document_type_id'])
            ->map(function ($serie) use ($dates, $groups, $key) {
                $records = $groups->get($key($serie->establishment_id, $serie->document_type_id, $serie->number), collect());
                $numbers = $records->pluck('number')->map(fn ($number) => (int) $number)->unique()->values();
                $start = $numbers->first() ?? 0;
                $end = $numbers->last() ?? 0;
                $missing = [];
                $previous = $start;
                foreach ($numbers as $number) {
                    if ($number > $previous + 1) {
                        $first = $previous + 1;
                        $last = $number - 1;
                        $missing[] = $last - $first > 1000 ? "$first–$last" : implode(', ', range($first, $last));
                    }
                    $previous = $number;
                }
                $byState = $records->groupBy('state_type_id');
                $numbersFor = fn ($state) => $byState->get($state, collect())->pluck('number')->all();
                $registered = $numbersFor('01');
                $sent = $numbersFor('03');
                $accepted = $numbersFor('05');
                $observed = $numbersFor('07');
                $rejected = $numbersFor('09');
                $canceled = $numbersFor('11');
                $byVoiding = $numbersFor('13');

                return [
                    'serie' => $serie,
                    'start' => $start,
                    'end' => $end,
                    'diff' => implode(', ', $missing),
                    'registered' => join(', ', $registered),
                    'sent' => join(', ', $sent),
                    'accepted' => join(', ', $accepted),
                    'observed' => join(', ', $observed),
                    'rejected' => join(', ', $rejected),
                    'canceled' => join(', ', $canceled),
                    'byVoiding' => join(', ', $byVoiding),
                    'min' => $dates['min']->toIsoString(),
                    'max' => $dates['max']->toIsoString(),
                ];
            });
    }
}
