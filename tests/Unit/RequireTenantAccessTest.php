<?php

namespace Tests\Unit;

use App\Http\Middleware\RequireTenantAccess;
use App\Models\Tenant\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Mockery;
use PHPUnit\Framework\TestCase;

final class RequireTenantAccessTest extends TestCase
{
    use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;

    /** @dataProvider permissions */
    public function test_requires_both_module_and_matching_level($moduleId, bool $hasLevel, bool $allowed): void
    {
        $request = Request::create('/purchase-orders', 'POST', [], [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        $user = Mockery::mock(User::class);
        $request->setUserResolver(fn () => $user);
        $modules = Mockery::mock();
        $user->shouldReceive('modules')->once()->andReturn($modules);
        $modules->shouldReceive('where')->with('value', 'purchases')->once()->andReturnSelf();
        $modules->shouldReceive('value')->with('modules.id')->once()->andReturn($moduleId);
        if ($moduleId) {
            $levels = Mockery::mock();
            $user->shouldReceive('levels')->once()->andReturn($levels);
            $levels->shouldReceive('where')->with('module_id', $moduleId)->once()->andReturnSelf();
            $levels->shouldReceive('where')->with('value', 'purchases_orders')->once()->andReturnSelf();
            $levels->shouldReceive('exists')->once()->andReturn($hasLevel);
        }

        if (!$allowed) {
            $this->expectException(AuthorizationException::class);
        }
        $result = (new RequireTenantAccess())->handle($request, fn () => 'ok', 'purchases.purchases_orders');
        self::assertSame('ok', $result);
    }

    public static function permissions(): array
    {
        return [
            'missing module' => [null, true, false],
            'missing level' => [4, false, false],
            'assigned module and level' => [4, true, true],
        ];
    }
}
