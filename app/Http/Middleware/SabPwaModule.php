<?php

namespace App\Http\Middleware;

use DOMDocument;
use DOMElement;
use DOMText;
use Illuminate\Http\Request;
use Illuminate\View\Factory;
use JsonException;

/** Reuse the authorized Blade section as data for the existing Vue registry. */
final class SabPwaModule
{
    public ?array $payload = null;
    public bool $reusable = false;
    public ?string $welcome = null;

    public function __construct(public readonly string $layout, private readonly bool $compact)
    {
    }

    public function prepare(Factory $views, Request $request, bool $collapsed, bool $invoice, string $variant = 'main'): bool
    {
        // LiveApp owns its own runtime. Its original public resources are selected by the local client.
        if ($variant === 'mobile') {
            if (!$this->compact) return false;
            $this->payload = ['layout' => $this->layout, 'variant' => 'mobile', 'nodes' => []];
            return true;
        }
        $section = $variant === 'menu' ? 'lista' : 'content';
        $script = trim($views->yieldPushContent('scripts'));
        $style = trim($views->yieldPushContent('styles'));
        if (array_diff(array_keys($views->getSections()), [$section])) {
            return false;
        }
        // Never evaluate scripts supplied in a response. These two original hooks have local implementations.
        $hook = null;
        if ($script !== '' && $script !== '<script></script>') {
            if ($request->is('documents', 'contingencies') && str_contains($script, '.tableScrollTop')) {
                $hook = 'scroll';
            } elseif ($request->is('documents/create_tensu') && str_contains($script, '#card-click')) {
                $hook = 'card';
            } else {
                return false;
            }
        }
        $styles = [];
        if ($style !== '') {
            if ($request->is('pos', 'pos/fast', 'pos/garage', 'pos/payment')) {
                $styles['pos'] = '/css/pos.css';
            } elseif ($request->is('documents/create', 'contingencies/create', 'documents/create_tensu', 'list-settings')
                && preg_match('~^<style[^>]*>([^<]+)</style>$~sD', $style, $css)) {
                $styles[hash('sha256', $css[1])] = $css[1];
            } else {
                return false;
            }
        }
        // Full pages with unmanaged Blade stacks must not leak their styles or scripts to another module.
        $content = trim($views->yieldContent($section));
        if ($request->is('dashboard') && str_contains($content, 'class="card welcome-component"')) {
            $offset = strpos($content, '<tenant-dashboard-index');
            if ($offset === false) return false;
            // Reuse the authorized panel in memory only when all its actions still match.
            $this->welcome = hash('sha256', substr($content, 0, $offset));
            $content = substr($content, $offset);
        }
        if ($content === '' || ($request->boolean('fullscreen') && $variant !== 'pos')) return false;
        $this->reusable = $script === '' && $style === '';
        if (!$this->compact) return false;

        $count = 0;
        $nodes = self::parseSection($content, $request, $count);
        if (!$nodes || (!$count && $variant !== 'menu' && !$request->is('charge_discounts', 'list-settings', 'list-extras', 'list-reports', 'pos/payment', 'guest-register/pending-payment'))) return false;
        $menu = [];
        if ($variant === 'menu') {
            $partial = $views->make('restaurant::layouts.partials.mobile_menu')->render();
            $menu = self::parseSection($partial, $request, $count);
            if (!$menu) return false;
        }
        $this->payload = ['nodes' => $nodes, 'welcome' => $this->welcome, 'layout' => $this->layout,
            'variant' => $variant, 'hook' => $hook, 'styles' => $styles, 'collapsed' => $collapsed, 'invoice' => $invoice];
        if ($menu) $this->payload['menu'] = $menu;
        return true;
    }

    private static function parseSection(string $content, Request $request, int &$count): ?array
    {
        $tree = new DOMDocument();
        $loaded = @$tree->loadHTML('<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>'.$content.'</body></html>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        if (!$loaded || $tree->getElementsByTagName('body')->length !== 1) return null;
        return self::nodes($tree->getElementsByTagName('body')->item(0), $count, $request->getSchemeAndHttpHost());
    }

    // Only static wrappers and registered components. Never evaluate expressions or scripts.
    private static function nodes(DOMElement $parent, int &$count, string $origin): ?array
    {
        $nodes = [];
        foreach ($parent->childNodes as $node) {
            if ($node->nodeType === XML_COMMENT_NODE || ($node instanceof DOMText && trim($node->textContent) === '')) continue;
            if ($node instanceof DOMText) {
                $nodes[] = $node->textContent;
                continue;
            }
            if (!$node instanceof DOMElement) return null;
            $tag = $node->tagName;
            $component = preg_match('/^[a-z][a-z0-9_]*-[a-z0-9_-]+$/D', $tag);
            if (!$component && !in_array($tag, [
                'div','section','header','span','h1','h2','h3','h4','h5','h6','a','i','strong','p','small','br',
                'ol','ul','li','hr','button','input','b','table','tbody','thead','tr','td','th','template','svg','path','rect','circle','line',
                'polyline','polygon','g','article','label','em','nav','img',
            ], true)) {
                return null;
            }
            if ($component) ++$count;
            $attrs = [];
            foreach ($node->attributes as $attr) {
                $name = $attr->name;
                if ($component && preg_match('/^:[a-z][a-z0-9_-]*$/D', $name)
                    && preg_match("/^'([^'\\\\\\r\\n]*)'$/D", trim($attr->value), $literal)) {
                    $attrs[$name] = json_encode($literal[1], JSON_THROW_ON_ERROR);
                    continue;
                }
                if ($component && preg_match('/^:[a-z][a-z0-9_-]*$/D', $name)) {
                    try {
                        json_decode($attr->value, true, 512, JSON_THROW_ON_ERROR);
                    } catch (JsonException) {
                        return null;
                    }
                    // Preserve JSON numbers verbatim until the browser binds them.
                    $attrs[$name] = $attr->value;
                } elseif (preg_match('/^(?:class|id|title|role|aria-[a-z-]+|data-[a-z-]+)$/D', $name)
                    || ($component && preg_match('/^(?!on|v-|is$|ref$|key$|slot$|style$|constructor$|prototype$)[a-z][a-z0-9_-]*$/D', $name))
                    || ($tag === 'img' && $name === 'alt')
                    || ($tag === 'img' && $name === 'src'
                        && (str_starts_with($attr->value, $origin.'/storage/uploads/logos/') || $attr->value === $origin.'/logo/tulogo.png'))
                    || ($tag === 'template' && $name === 'slot')
                    || (in_array($tag, ['input', 'button'], true) && $name === 'type' && in_array($attr->value, ['text','button'], true))
                    || ($tag === 'a' && $name === 'target' && $attr->value === '_blank')
                    || ($tag === 'a' && $name === 'href' && str_starts_with($attr->value, 'https://') && filter_var($attr->value, FILTER_VALIDATE_URL))
                    || ($name === 'style' && !preg_match('/url|@import|expression|[<>{}]/i', $attr->value))
                    || (in_array($tag, ['svg','path','rect','circle','line','g','polyline','polygon'], true)
                        && preg_match('/^(?:xmlns|viewbox|width|height|fill|stroke[-a-z]*|d|x|y|x1|x2|y1|y2|rx|ry|cx|cy|r|points|transform|opacity|fill-rule|clip-rule)$/D', $name))
                    || ($tag === 'a' && $name === 'href' && ($attr->value === '#' || str_starts_with($attr->value, $origin.'/')))
                    || ($tag === 'a' && $name === 'href' && preg_match('~^/(?!/)[^\\\\]*$~D', $attr->value))) {
                    $attrs[$name === 'viewbox' ? 'viewBox' : $name] = $attr->value;
                } else {
                    return null;
                }
            }
            $children = self::nodes($node, $count, $origin);
            if ($children === null) return null;
            $nodes[] = ['tag' => $tag, 'attrs' => $attrs, 'children' => $children];
        }
        return $nodes;
    }
}
