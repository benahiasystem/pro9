<?php

namespace Modules\Accounting\Tests;

use DateTimeImmutable;
use Modules\Accounting\Domain\{ApiProblem, ReconciliationSchedulePlan as Plan};
use PHPUnit\Framework\TestCase;

final class ReconciliationSchedulePlanTest extends TestCase
{
    private function plan(array $values = []): array
    {
        return Plan::normalize([...['daily_time' => '03:00', 'recent_months' => 2, 'historical_months' => []], ...$values]);
    }

    public function test_calendar_months_remain_comparable_across_days_and_year_boundaries(): void
    {
        $plan = $this->plan(['historical_months' => ['2024-02', '2025-12']]);
        $expected = [['key' => 'month:2024-02', 'from' => '2024-02-01', 'to' => '2024-02-29'], ['key' => 'month:2025-12', 'from' => '2025-12-01', 'to' => '2025-12-31'], ['key' => 'month:2026-01', 'from' => '2026-01-01', 'to' => '2026-01-31']];
        $months = fn($day) => array_values(array_filter(Plan::partitions($plan, $day), fn($part) => str_starts_with($part['key'], 'month:')));
        $this->assertSame($expected, $months('2026-01-01'));
        $this->assertSame($expected, $months('2026-01-31'));
        $this->assertCount(1, Plan::partitions($this->plan(['recent_months' => 12]), '2000-01-01'));
    }

    public function test_daily_only_scope_can_fit_a_busy_month_without_silently_splitting_a_failed_month(): void
    {
        $plan = $this->plan(['recent_months' => 0]);
        $this->assertSame([['key' => 'day:2024-02-29', 'from' => '2024-02-29', 'to' => '2024-02-29']], Plan::partitions($plan, '2024-03-01'));
        $this->assertSame([['key' => 'day:2025-12-31', 'from' => '2025-12-31', 'to' => '2025-12-31']], Plan::partitions($plan, '2026-01-01'));
        $plan = $this->plan(['recent_months' => 12, 'historical_months' => ['2001-01', '2002-01', '2003-01', '2004-01']]);
        $this->assertCount(17, Plan::partitions($plan, '2026-11-17'));
    }

    public function test_daily_slots_use_caracas_not_the_worker_timezone_and_keep_a_bounded_backlog(): void
    {
        $plan = $this->plan();
        $this->assertSame([], Plan::dueDates($plan, '2026-11-17', null, new DateTimeImmutable('2026-11-17T06:59:59Z')));
        $this->assertSame(['2026-11-17'], Plan::dueDates($plan, '2026-11-17', null, new DateTimeImmutable('2026-11-17T07:00:00Z')));
        $first = Plan::dueDates($plan, '2026-11-10', null, new DateTimeImmutable('2026-11-17T12:00:00Z'));
        $this->assertSame(['2026-11-10', '2026-11-11', '2026-11-12'], $first);
        $this->assertSame(['2026-11-13', '2026-11-14', '2026-11-15'], Plan::dueDates($plan, '2026-11-10', end($first), new DateTimeImmutable('2026-11-17T12:00:00Z')));
    }

    public function test_future_additional_months_cannot_be_labeled_historical_or_silently_omitted_during_catch_up(): void
    {
        $plan = $this->plan(['historical_months' => ['2026-11']]);
        Plan::validateAt($plan, '2026-11-17');
        $this->assertCount(3, Plan::partitions($plan, '2026-11-17'));
        foreach (['2026-10-31', '2025-01-01'] as $day) {
            try { Plan::partitions($plan, $day); $this->fail('No se omite una parte futura de un plan autorizado.'); } catch (ApiProblem $error) { $this->assertSame('RECONCILIATION_SCHEDULE_FUTURE_MONTH', $error->errorCode); }
        }
        $this->expectException(ApiProblem::class);
        Plan::validateAt($this->plan(['historical_months' => ['2099-12']]), '2026-11-17');
    }

    public function test_late_observations_keep_the_actual_read_time_instead_of_claiming_a_past_snapshot(): void
    {
        $facts = Plan::observation($this->plan(), '2026-11-15', new DateTimeImmutable('2026-11-17T12:00:00Z'));
        $this->assertSame('2026-11-15T03:00:00-04:00', $facts['scheduled_for']);
        $this->assertSame('2026-11-17T08:00:00-04:00', $facts['observed_at']);
        $this->assertTrue($facts['delayed']); $this->assertSame(190800, $facts['delay_seconds']);
        $this->assertSame('current_state_at_observed_at', $facts['state_basis']);
        $this->expectException(ApiProblem::class);
        Plan::observation($this->plan(), '2026-11-18', new DateTimeImmutable('2026-11-17T12:00:00Z'));
    }

    public function test_operation_identity_is_stable_for_retries_and_distinct_for_owner_grant_day_and_partition(): void
    {
        $values = ['tenant-a', 'org-a', 'book-a', 'grant-a', str_repeat('a', 64), '2026-11-17', 'month:2026-11'];
        $key = Plan::operationKey(...$values); $this->assertSame($key, Plan::operationKey(...$values)); $this->assertMatchesRegularExpression('/^[a-zA-Z0-9_.:-]{8,100}$/D', $key);
        foreach ([0 => 'tenant-b', 1 => 'org-b', 2 => 'book-b', 3 => 'grant-b', 4 => str_repeat('b', 64), 5 => '2026-11-18', 6 => 'month:2026-10'] as $index => $value) {
            $changed = $values; $changed[$index] = $value; $this->assertNotSame($key, Plan::operationKey(...$changed));
        }
    }

    public function test_operation_identity_rejects_future_or_misdated_parts_before_an_attempt_is_reserved(): void
    {
        foreach (['month:2099-12', 'day:2026-11-17', 'day:2026-11-15', 'day:2026-02-31'] as $partition) {
            try { Plan::operationKey('tenant-a', 'org-a', 'book-a', 'grant-a', str_repeat('a', 64), '2026-11-17', $partition); $this->fail('La identidad no autoriza otra fecha.'); }
            catch (ApiProblem $error) { $this->assertContains($error->errorCode, ['RECONCILIATION_SCHEDULE_PLAN', 'RECONCILIATION_SCHEDULE_DATE']); }
        }
    }

    public function test_invalid_or_reinterpreted_plans_do_not_invent_an_automatic_scope(): void
    {
        foreach ([['daily_time' => '3:00'], ['daily_time' => '24:00'], ['recent_months' => '2'], ['recent_months' => 0, 'include_previous_day' => false], ['include_previous_day' => 1], ['recent_months' => 13], ['historical_months' => ['2026-13']], ['historical_months' => ['2026-01', '2026-01']], ['historical_months' => ['2020-01', '2021-01', '2022-01', '2023-01', '2024-01']]] as $values) {
            try { $this->plan($values); $this->fail('El alcance debe ser explícito y acotado.'); } catch (ApiProblem $error) { $this->assertSame('RECONCILIATION_SCHEDULE_PLAN', $error->errorCode); }
        }
        foreach ([['timezone' => 'UTC'], ['automatic_approval' => true], ['format' => 'future-format']] as $change) {
            try { Plan::verify([...$this->plan(), ...$change]); $this->fail('No se reinterpreta un plan sellado.'); } catch (ApiProblem $error) { $this->assertSame('RECONCILIATION_SCHEDULE_INTEGRITY', $error->errorCode); }
        }
    }
}
