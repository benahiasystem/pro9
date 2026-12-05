<?php

namespace Modules\Accounting\Services;

use Illuminate\Console\Scheduling\Schedule;

/** Prepare the module hook; installation never edits a machine's crontab. */
final class ReconciliationScheduleRegistration
{
    private \WeakMap $registered;
    public function __construct() { $this->registered = new \WeakMap(); }

    public function register(Schedule $schedule): void
    {
        if (!config('accounting.reconciliation_schedule.enabled', false) || isset($this->registered[$schedule])) { return; }
        $schedule->command('tenancy:run', ['accounting:reconciliation-schedules', '--option' => ['limit=3', 'parts=51', 'automatic=1']])->everyMinute()->withoutOverlapping(15)->name('accounting-reconciliation-schedules');
        $this->registered[$schedule] = true;
    }
}
