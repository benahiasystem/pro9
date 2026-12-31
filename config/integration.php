<?php

return [
    'enabled' => env('SAB_INTEGRATION_V1', false),
    'user_tokens' => env('SAB_INTEGRATION_USER_TOKENS', false),
    'exports' => env('SAB_INTEGRATION_EXPORTS', false),
    'subscriptions' => env('SAB_INTEGRATION_SUBSCRIPTIONS', false),
    'notifications' => env('SAB_INTEGRATION_NOTIFICATIONS', false),
    'fiscal' => env('SAB_INTEGRATION_FISCAL', false),
];
