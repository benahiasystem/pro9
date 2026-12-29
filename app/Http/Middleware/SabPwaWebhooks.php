<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Modules\Webhook\Models\WebhookSubscription;

final class SabPwaWebhooks
{
    public static function draft(Request $request, callable $next)
    {
        abort_if($request->query->count() || $request->allFiles(), 422);
        if ($request->isMethod('POST')) {
            abort_unless($request->isJson() && !array_diff(array_keys($request->all()), ['id', 'name', 'url', 'events']), 422);
            $request->validate([
                'id' => 'nullable|integer|min:1',
                'name' => ['required', 'string', 'max:100', 'not_regex:/[<>]/'],
                'url' => ['required', 'url', 'max:500', 'regex:~^https://[a-z0-9.-]+(?:/[^?#\s]*)?$~iD'],
                'events' => 'required|array|min:1|max:100',
                'events.*' => 'required|string|distinct',
            ]);
            $id = $request->input('id');
            $request->attributes->set('sabWebhookDraft', true);
            $request->merge(['is_active' => false]);
        } else {
            $id = $request->route('id');
            abort_unless(preg_match('/^[1-9][0-9]{0,17}$/D', $id), 404);
        }

        return (new WebhookSubscription())->getConnection()->transaction(function () use ($id, $request, $next) {
            if ($id !== null) {
                $subscription = WebhookSubscription::lockForUpdate()->findOrFail($id);
                abort_if($subscription->is_active || $subscription->disabled_at || $subscription->deliveries()->exists(), 403);
            }
            return $next($request);
        });
    }
}
