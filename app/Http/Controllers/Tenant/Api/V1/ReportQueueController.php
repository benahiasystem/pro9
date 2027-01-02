<?php

namespace App\Http\Controllers\Tenant\Api\V1;

use App\Services\Integration\GenerateExport;
use App\Services\Integration\ReportSource;
use App\Tenancy\Environment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class ReportQueueController extends Endpoint
{
    private const COLUMNS = 'id public_id report date_start date_end status rows checksum expires_at created_at';

    private function owned(Request $request)
    {
        return DB::connection('tenant')->table('integration_exports')
            ->where('establishment_id',$request->user()->establishment_id)
            ->where('user_id',$request->user()->id)
            ->whereIn('report',array_filter(array_keys(ReportSource::REPORTS),
                fn ($name)=>ReportSource::allowed($request->user(),$name)))
            ->where('key_id',$request->attributes->get('integration.key'));
    }

    public function create(Request $request)
    {
        $driver = config('queue.connections.'.config('queue.default').'.driver');
        abort_if(in_array($driver, [null, 'sync', 'null'], true), 503, 'Se requiere una cola asíncrona.');
        $dates = $this->input($request, [
            'date_start'=>'required|date_format:Y-m-d',
            'date_end'=>'required|date_format:Y-m-d|after_or_equal:date_start',
        ]);
        abort_if($request->date('date_start')->diffInDays($request->date('date_end')) > 31,422);
        $actor = $request->user();
        abort_unless(ReportSource::allowed($actor,$request->route()->getAction('report')),403);
        $uuid = (string)Str::uuid();
        $tenant = app(Environment::class)->tenant()->uuid;
        $db = DB::connection('tenant');
        $db->transaction(function () use ($request, $actor, $tenant, $uuid, $dates, $db) {
            abort_unless($db->table('users')->where('id',$actor->id)->lockForUpdate()->first(),403);
            abort_if($this->owned($request)->where('status','queued')->where('expires_at','>',now())->count() >= 3, 429);
            $db->table('integration_exports')->insert($dates + [
                'user_id'=>$actor->id, 'establishment_id'=>$actor->establishment_id,
                'key_id'=>$request->attributes->get('integration.key'), 'public_id'=>$uuid,
                'report'=>$request->route()->getAction('report'), 'expires_at'=>now()->addHours(24),
                'created_at'=>now(),'updated_at'=>now(),
            ]);
        });
        GenerateExport::dispatch($tenant, $uuid)->afterCommit();
        return response()->json($this->record($request, $uuid), 202);
    }

    public function index(Request $request): array
    {
        return $this->page($request, $this->owned($request)->where('expires_at','>', now()), explode(' ', self::COLUMNS));
    }

    public function record(Request $request, string $uuid): array
    {
        $row = $this->owned($request)->where('public_id',$uuid)->first(explode(' ',self::COLUMNS));
        abort_unless($row,404);
        abort_if(now()->gte($row->expires_at),410);
        return ['success'=>true,'data'=>$row];
    }

    public function download(Request $request, string $uuid)
    {
        $row = $this->record($request, $uuid)['data'];
        abort_unless($row->status === 'ready',409);
        $file = GenerateExport::file(app(Environment::class)->tenant()->uuid, $row->public_id);
        $disk = Storage::disk('local');
        abort_unless($disk->exists($file),410);
        abort_unless(hash_equals($row->checksum,hash_file('sha256',$disk->path($file))),409);
        $zip = $row->report === 'massive-documents';
        return $disk->download($file, $row->report.'-'.$row->public_id.($zip ? '.zip' : '.csv'),[
            'Content-Type'=>$zip ? 'application/zip' : 'text/csv; charset=utf-8', 'X-Checksum-SHA256'=>$row->checksum,
        ]);
    }
}
