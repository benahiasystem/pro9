<?php

namespace Tests\Unit;

use App\Http\Middleware\TenantIntegration;
use App\Http\Middleware\TenantMutation;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class TenantIntegrationRoutesTest extends TestCase
{
    public function test_idempotent_replay_uses_an_isolated_database_and_detects_conflicts(): void
    {
        if (!extension_loaded('pdo_sqlite')) self::markTestSkipped('Requiere SQLite en memoria.');
        $process = new \Symfony\Component\Process\Process([PHP_BINARY, dirname(__DIR__).'/Support/tenant_mutation_replay.php']);
        $process->mustRun();
        self::assertSame('OK',trim($process->getOutput()));
    }

    public function test_v1_routes_resolve_and_check_tenant_permissions_before_replay(): void
    {
        $previous = Facade::getFacadeApplication();
        $container = \Illuminate\Container\Container::getInstance();
        $app = new Application(dirname(__DIR__,2));
        $router = new Router(new Dispatcher($app), $app);
        $app->instance('router', $router);
        Facade::clearResolvedInstance('router');
        Facade::setFacadeApplication($app);
        try {
            $router->namespace('App\Http\Controllers')->prefix('api/v1')
                ->group(dirname(__DIR__,2).'/routes/tenant-v1.php');
            $spec = json_decode(file_get_contents(dirname(__DIR__,2).'/docs/sab-v1.openapi.json'),true,512,JSON_THROW_ON_ERROR);
            $methods = [];
            foreach ($spec['paths'] as $uri=>$operations) {
                if (str_starts_with($uri,'/v1/')) foreach (array_keys($operations) as $verb) {
                    $methods[strtoupper($verb).' api'.$uri] = true;
                }
            }
            self::assertSame(count($methods),count($router->getRoutes()));
            foreach ($router->getRoutes() as $route) {
                $handler = new ReflectionMethod(...explode('@',$route->getActionName()));
                self::assertTrue($handler->isPublic(),$route->uri());
                $verb = $route->methods()[0];
                $resource = $spec['paths'][substr($route->uri(),3)][strtolower($verb)];
                self::assertSame($route->getActionName(),$resource['x-sab-controller']);
                unset($methods[$verb.' '.$route->uri()]);
                $stack = $route->middleware();
                if (str_contains($route->uri(), '/subscriptions/')) {
                    self::assertContains('check.email.verified',$stack);
                    self::assertContains('tenant.access:full_suscription_app',$stack);
                }
                $access = array_keys(array_filter($stack, fn ($name) => str_starts_with($name,'tenant.access:')));
                self::assertNotEmpty($access, $route->uri());
                self::assertSame($resource['x-sab-access'],array_values(array_intersect_key($stack,array_flip($access))));
                if (!in_array('GET',$route->methods(),true)) {
                    self::assertContains(TenantMutation::class,$stack);
                    self::assertLessThan(array_search(TenantMutation::class,$stack,true),max($access));
                }
            }
            self::assertSame([],$methods);
        } finally {
            Facade::clearResolvedInstance('router');
            Facade::setFacadeApplication($previous);
            \Illuminate\Container\Container::setInstance($container);
        }
    }
}
