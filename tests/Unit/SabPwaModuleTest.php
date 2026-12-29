<?php

namespace Tests\Unit;

use App\Http\Middleware\SabPwaModule;
use Illuminate\Http\Request;
use Illuminate\View\Factory;
use PHPUnit\Framework\TestCase;

final class SabPwaModuleTest extends TestCase
{
    private function section(string $html, bool $compact = true, string $script = ''): SabPwaModule
    {
        $view = $this->createMock(Factory::class);
        $view->method('getSections')->willReturn(['content' => $html]);
        $view->method('yieldContent')->willReturn($html);
        $view->method('yieldPushContent')->willReturnCallback(fn ($key) => $key === 'scripts' ? $script : '');
        $module = new SabPwaModule('layout', $compact);
        $module->prepare($view, Request::create('/items'), false, false);
        return $module;
    }

    public function test_bound_values_preserve_the_original_json_and_text(): void
    {
        $module = $this->section('<tenant-items-index type="PRODUCTS" :amount="10.0100" :enabled="false" :configuration="{&quot;company&quot;:&quot;A &amp; B&quot;}"></tenant-items-index>');
        $node = $module->payload['nodes'][0];
        self::assertSame('tenant-items-index', $node['tag']);
        self::assertSame('PRODUCTS', $node['attrs']['type']);
        self::assertSame('10.0100', $node['attrs'][':amount']);
        self::assertSame('false', $node['attrs'][':enabled']);
        self::assertSame('{"company":"A & B"}', $node['attrs'][':configuration']);
        self::assertFalse($module->payload['invoice']);
        self::assertFalse($module->payload['collapsed']);
    }

    public function test_standalone_views_require_a_compatible_layout_and_keep_their_original_content(): void
    {
        $view = $this->createMock(Factory::class);
        $content = '<tenant-pos-index :is-print="false"></tenant-pos-index>';
        $menu = '<div><img alt="Logo" src="https://qa.localhost/logo/tulogo.png"><h1>La Carta</h1><span>A &amp; B</span></div>';
        $view->method('yieldContent')->willReturnCallback(fn ($section) => $section === 'lista' ? $menu : $content);
        $view->method('getSections')->willReturnOnConsecutiveCalls(['content' => $content], ['content' => $content], ['lista' => $menu]);
        $view->method('yieldPushContent')->willReturn('');
        $menuView = $this->createMock(\Illuminate\Contracts\View\View::class);
        $menuView->method('render')->willReturn('<nav><ul><li><a href="#">Categorías</a></li></ul></nav>');
        $view->method('make')->with('restaurant::layouts.partials.mobile_menu')->willReturn($menuView);
        $module = new SabPwaModule('layout', true);
        $pos = Request::create('/pos?fullscreen=1');
        self::assertFalse($module->prepare($view, $pos, false, false));
        self::assertTrue($module->prepare($view, $pos, false, false, 'pos'));
        self::assertSame('tenant-pos-index', $module->payload['nodes'][0]['tag']);
        self::assertSame('pos', $module->payload['variant']);

        $request = Request::create('https://qa.localhost/lista');
        self::assertTrue($module->prepare($view, $request, false, false, 'menu'));
        self::assertSame('nav', $module->payload['menu'][0]['tag']);
        self::assertSame('A & B', $module->payload['nodes'][0]['children'][2]['children'][0]);
        self::assertFalse((new SabPwaModule('old', false))->prepare($view, Request::create('/live-app'), false, false, 'mobile'));
    }

    public function test_unknown_expressions_and_custom_stacks_keep_the_original_document(): void
    {
        $tag = '<tenant-items-index></tenant-items-index>';
        self::assertNull($this->section($tag, false)->payload);
        self::assertNull($this->section($tag, true, '<script>custom()</script>')->payload);
        self::assertNull($this->section('<tenant-items-index :role="role()"></tenant-items-index>')->payload);
        self::assertNull($this->section('<div onclick="x()">'.$tag.'</div>')->payload);
        self::assertNull($this->section('<script>custom()</script>'.$tag)->payload);
        self::assertNull($this->section('<a href="javascript:void(0)">'.$tag.'</a>')->payload);
    }
}
