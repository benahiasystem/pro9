<?php

namespace Modules\Accounting\Http\Controllers;

use Illuminate\Http\{Request, Response};
use Illuminate\Support\Facades\Validator;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Modules\Accounting\Models\FiscalRecord;
use Modules\Accounting\Services\{AuditService, FiscalRegisterCsv, FiscalRegisterLedger, FormalFiscalRegister, OrdinaryFiscalRegister};
use Modules\Accounting\Domain\{ApiProblem, CompanyContext};
use Modules\Accounting\Support\{ReconciliationHash, TenantDB as DB};
final class FiscalRegisterController extends \App\Http\Controllers\Controller
{
    public function index(Request $request): array
    {
        $filters = $this->filters($request);
        return ['data' => DB::readSnapshot(fn() => $this->register($filters))];
    }

    public function export(Request $request, FiscalRegisterCsv $csv): Response
    {
        $token = Validator::make($request->all(), [
            'review_token' => 'required|string|regex:/^[a-f0-9]{64}$/D',
        ])->validate()['review_token'];
        $filters = $this->filters($request);
        $register = DB::readSnapshot(fn() => $this->register($filters));
        if (!hash_equals($register['review_token'], $token)) {
            throw new ApiProblem('FISCAL_REGISTER_CHANGED', 'El registro fiscal cambió. Consulta de nuevo antes de descargar.', 409);
        }
        $content = $csv->write($register);
        $hash = hash('sha256', $content);
        app(AuditService::class)->record($request->user()->id, 'fiscal_register.exported', 'company', $register['company']['id'],
            ['from' => $register['from'], 'to' => $register['to'], 'side' => $register['side'],
                'query_sha256' => $token, 'sha256' => $hash, 'format_version' => $register['format_version']]);
        $name = 'registro-fiscal-' . $register['side'] . '-' . $register['from'] . '-a-' . $register['to'] . '.csv';
        return new Response($content, 200, ['Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $name . '"', 'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff', 'X-Accounting-Artifact-SHA256' => $hash]);
    }

    private function filters(Request $request): array
    {
        return Validator::make($request->all(), ['from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d', 'side' => 'required|in:sales,purchases'])->validate();
    }

    private function register(array $input): array
    {
        if ($input['from'] > $input['to']) {
            throw new ApiProblem('INVALID_DATE_RANGE', 'Revisa el intervalo de fechas fiscales.');
        }
        $records = FiscalRecord::whereBetween('event_date', [$input['from'], $input['to']])->whereIn('status', ['validated', 'source_changed', 'voided'])->where('kind', 'like', ($input['side'] === 'sales' ? 'sale_' : 'purchase_') . '%')->orderBy('event_date')->orderBy('created_at')->orderBy('id')->get();
        $sections = [];
        foreach ($records->groupBy('profile') as $profile => $group) {
            $totals = array_fill_keys(FiscalRecord::AMOUNT_FIELDS, BigDecimal::zero());
            $rows = [];
            foreach ($group as $record) {
                $snapshot = $record->rule_snapshot['document'] ?? null;
                if (!$snapshot) {
                    throw new ApiProblem('FISCAL_SNAPSHOT_REQUIRED', 'El registro necesita completar su evidencia histórica antes de generar el libro.', 409);
                }
                $projection = $record->projectedAmounts();
                $amounts = [];
                foreach ($projection['amounts_ves_exact'] as $key => $exact) {
                    $amount = BigDecimal::of($exact);
                    $amounts[$key] = (string) $amount->toScale(2, RoundingMode::HALF_UP);
                    $totals[$key] = $totals[$key]->plus($amount);
                }
                $rows[] = ['id' => $record->id, 'document_id' => $record->source_document_id, 'version' => $record->version, 'fiscal_date' => $record->event_date->format('Y-m-d'), 'fiscal_period' => $record->fiscal_period, 'issue_date' => $snapshot['issue_date'] ?? null, 'kind' => $record->kind, 'number' => $snapshot['number'], 'control_number' => $snapshot['fiscal_control'] ?? null, 'party' => $snapshot['party'], 'original_currency' => $snapshot['currency'], 'amounts_ves' => $amounts, ...$projection, 'status' => $record->status, 'rule_snapshot' => $record->rule_snapshot, 'related_document_id' => $snapshot['related_document_id'] ?? null];
            }
            $side = $input['side'] === 'sales' ? 'ventas' : 'compras';
            $ledger = app(FiscalRegisterLedger::class)->evidence($rows);
            foreach ($rows as &$row) { $row['ledger'] = $ledger[$row['id']]; }
            unset($row);
            $title = $profile === 'ordinary' ? 'Libro de ' . $side . ' · contribuyente ordinario' : 'Relación de ' . $side . ' · ' . ($profile === 'formal' ? 'contribuyente formal' : 'perfil exento');
            $sections[] = ['profile' => $profile, 'title' => $title, 'rows' => $rows, 'totals' => array_map(fn($amount) => (string) $amount->toScale(2, RoundingMode::HALF_UP), $totals),
                ...match ($profile) {
                    'formal' => ['formal_months' => app(FormalFiscalRegister::class)->months($rows, $input['side'], $input['from'], $input['to'])],
                    'ordinary' => ['ordinary_months' => app(OrdinaryFiscalRegister::class)->months($rows, $input['from'], $input['to'])],
                    default => [],
                }];
        }
        $context = app(CompanyContext::class);
        $data = ['company' => $context->company()->only(['id', 'name', 'tax_id']), 'from' => $input['from'], 'to' => $input['to'],
            'side' => $input['side'], 'sections' => $sections, 'format_version' => FiscalRegisterCsv::FORMAT_VERSION, 'preliminary' => true];
        return [...$data, 'review_token' => ReconciliationHash::content($data), 'generated_at' => now()->toIso8601String()];
    }
}
