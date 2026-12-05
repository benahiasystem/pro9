<?php

namespace Modules\Accounting\Tests;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Console\Scheduling\{Schedule, EventMutex, SchedulingMutex};
use Modules\Accounting\Console\RunReconciliationSchedules;
use Modules\Accounting\Services\ReconciliationScheduleRegistration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;

/** Inspect registration only: no event execution, real mutex, tenant or DB. */
final class ReconciliationScheduleRegistrationTest extends TestCase
{
    public function test_dispatch_is_opt_in_and_registers_each_schedule_once_with_separate_hyn_options(): void
    {
        $previous = Container::getInstance(); $container = new Container(); Container::setInstance($container);
        try {
            $config = new Repository(['accounting' => ['reconciliation_schedule' => ['enabled' => false]]]); $container->instance('config', $config);
            $eventMutex = $this->createMock(EventMutex::class); $eventMutex->expects($this->never())->method('create');
            $schedulingMutex = $this->createMock(SchedulingMutex::class); $schedulingMutex->expects($this->never())->method('create');
            $container->instance(EventMutex::class, $eventMutex); $container->instance(SchedulingMutex::class, $schedulingMutex);
            $schedule = new Schedule('America/Caracas'); $registration = new ReconciliationScheduleRegistration(); $registration->register($schedule); $this->assertSame([], $schedule->events());
            $config->set('accounting.reconciliation_schedule.enabled', true); $registration->register($schedule); $registration->register($schedule);
            $this->assertCount(1, $schedule->events()); $event = $schedule->events()[0];
            $this->assertSame('* * * * *', $event->expression); $this->assertTrue($event->withoutOverlapping); $this->assertSame(15, $event->expiresAt);
            $this->assertStringContainsString('tenancy:run', $event->command); $this->assertStringContainsString('accounting:reconciliation-schedules', $event->command);
            foreach (['limit=3', 'parts=51', 'automatic=1'] as $option) { $this->assertStringContainsString("--option='" . $option . "'", $event->command); }
            $another = new Schedule('America/Caracas'); $registration->register($another); $this->assertCount(1, $another->events());
        } finally { Container::setInstance($previous); }
    }

    public function test_hyn_key_value_options_bind_to_the_child_command_without_boolean_flag_ambiguity(): void
    {
        $command = new RunReconciliationSchedules(); $parameters = [];
        // The installed Hyn runner splits each option exactly once at '='.
        foreach (['limit=3', 'parts=51', 'automatic=1'] as $option) { [$name, $value] = explode('=', $option, 2); $parameters['--' . $name] = $value; }
        $input = new ArrayInput($parameters, $command->getDefinition());
        $this->assertTrue($command->getDefinition()->getOption('automatic')->acceptValue());
        $this->assertSame('1', $input->getOption('automatic')); $this->assertSame('3', $input->getOption('limit')); $this->assertSame('51', $input->getOption('parts'));
        $manual = new ArrayInput([], $command->getDefinition()); $this->assertSame('0', $manual->getOption('automatic'));
        $this->assertTrue($command->getDefinition()->getOption('retry-failed')->acceptValue());
        $this->assertSame('0', $manual->getOption('retry-failed'));
        $retry = new ArrayInput(['--automatic' => '0', '--retry-failed' => '1'], $command->getDefinition());
        $this->assertSame('1', $retry->getOption('retry-failed'));
    }
}
