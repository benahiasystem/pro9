<?php

namespace Modules\Accounting\Tests;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Console\Scheduling\{Schedule, EventMutex, SchedulingMutex};
use Illuminate\Support\Facades\Facade;
use Modules\Accounting\Services\NativeChangeScheduleRegistration;
use PHPUnit\Framework\TestCase;

final class NativeChangeScheduleRegistrationTest extends TestCase
{
    public function test_native_stream_schedule_registers_only_explicit_anchored_tenants(): void
    {
        $previous = Container::getInstance();
        $previousFacade = Facade::getFacadeApplication();
        $container = new Container();
        Container::setInstance($container);
        Facade::setFacadeApplication($container);
        Facade::clearResolvedInstance('log');
        try {
            $config = new Repository(['accounting' => ['native_change_schedule' => ['enabled' => false]]]);
            $container->instance('config', $config);
            $container->instance('log', new \Psr\Log\NullLogger());
            $container->instance(EventMutex::class, $this->createMock(EventMutex::class));
            $container->instance(SchedulingMutex::class, $this->createMock(SchedulingMutex::class));
            $registration = new NativeChangeScheduleRegistration();
            $schedule = new Schedule('America/Caracas');
            $target = ['hostname' => 'one.contabilidad.localhost', 'epoch' => '11111111-1111-4111-8111-111111111111',
                'sequence' => 32, 'hash' => str_repeat('7', 64), 'limit' => 10];
            $config->set('accounting.native_change_schedule.targets', json_encode([$target]));
            $registration->register($schedule);
            $this->assertSame([], $schedule->events());

            $config->set('accounting.native_change_schedule.enabled', true);
            $config->set('accounting.native_change_schedule.targets', [$target, [...$target, 'hostname' => 'unsafe.localhost;echo']]);
            $registration->register($schedule);
            $this->assertSame([], $schedule->events());

            $config->set('accounting.native_change_schedule.targets', [$target, [...$target, 'hostname' => 'two.contabilidad.localhost']]);
            $registration->register($schedule);
            $registration->register($schedule);
            $events = $schedule->events();
            $this->assertCount(2, $events);
            $first = $events[0];
            $this->assertSame('* * * * *', $first->expression);
            $this->assertTrue($first->withoutOverlapping);
            $this->assertStringContainsString("accounting:native-changes 'publish'", $first->command);
            $this->assertStringContainsString('--automatic', $first->command);
            $this->assertStringContainsString('--hostname=', $first->command);
            $this->assertStringContainsString($target['hostname'], $first->command);
            $this->assertStringContainsString('--checkpoint-sequence=', $first->command);
            $this->assertStringContainsString($target['hash'], $first->command);
            $this->assertStringNotContainsString('tenancy:run', $first->command);
            $this->assertNotSame($first->description, $events[1]->description);
        } finally {
            Facade::clearResolvedInstance('log');
            Facade::setFacadeApplication($previousFacade);
            Container::setInstance($previous);
        }
    }
}
