<?php

namespace Modules\Accounting\Tests;

use Illuminate\Translation\{ArrayLoader, Translator};
use Illuminate\Validation\Factory;
use Modules\Accounting\Http\Controllers\ReconciliationScheduleController;
use PHPUnit\Framework\TestCase;

/** Real Laravel request-rule parsing; no tenant, application boot or database. */
final class ReconciliationScheduleInputTest extends TestCase
{
    private function input(): array
    {
        return ['reason' => 'Autorizar el alcance ficticio explícitamente.', 'consent' => true, 'binding_hash' => str_repeat('a', 64), 'plan' => ['daily_time' => '03:00', 'include_previous_day' => true, 'recent_months' => 2, 'historical_months' => ['2026-01']]];
    }

    private function accepts(array $data, string $action = 'configure'): bool
    {
        return (new Factory(new Translator(new ArrayLoader(), 'es')))->make($data, ReconciliationScheduleController::inputRules($action))->passes();
    }

    public function test_configure_accepts_both_hour_regex_branches_and_calendar_month_format(): void
    {
        foreach (['00:00', '03:00', '19:59', '20:00', '23:59'] as $hour) {
            $input = $this->input(); $input['plan']['daily_time'] = $hour;
            $this->assertTrue($this->accepts($input), 'Una hora válida no provoca un error interno del validador.');
        }
    }

    public static function malformedPlans(): array
    {
        return [[['daily_time' => '24:00']], [['historical_months' => ['2026-13']]], [['historical_months' => ['2026-01', '2026-01']]], [['historical_months' => ['2026-01', '2026-02', '2026-03', '2026-04', '2026-05']]], [['recent_months' => 1.5]], [['timezone' => 'UTC']], [['format' => 'client-decided']]];
    }

    /** @dataProvider malformedPlans */
    public function test_invalid_or_additional_plan_fields_are_rejected_instead_of_discarded(array $change): void
    {
        $input = $this->input(); $input['plan'] = [...$input['plan'], ...$change]; $this->assertFalse($this->accepts($input));
    }

    public function test_revoke_requires_the_selected_authorization_and_explicit_consent(): void
    {
        $input = ['reason' => 'Revocar explícitamente la autorización ficticia.', 'consent' => true, 'authorization_id' => '11111111-1111-4111-8111-111111111111', 'authorization_hash' => str_repeat('b', 64)];
        $this->assertTrue($this->accepts($input, 'revoke'));
        $this->assertFalse($this->accepts([...$input, 'consent' => false], 'revoke'));
        $this->assertFalse($this->accepts([...$input, 'authorization_id' => 'otro'], 'revoke'));
    }
}
