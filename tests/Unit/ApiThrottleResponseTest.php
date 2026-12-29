<?php

namespace Tests\Unit;

use App\Exceptions\Handler;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Tests\TestCase;

class ApiThrottleResponseTest extends TestCase
{
    public function test_pos_rate_limit_preserves_retry_headers_and_status(): void
    {
        $request = Request::create('/api/sellnow/offline-context', 'GET');
        $exception = new ThrottleRequestsException('Too Many Attempts.', null, [
            'Retry-After' => '19',
            'X-RateLimit-Remaining' => '0',
        ]);

        $response = app(Handler::class)->render($request, $exception);

        self::assertSame(429, $response->getStatusCode());
        self::assertSame('19', $response->headers->get('Retry-After'));
        self::assertSame('0', $response->headers->get('X-RateLimit-Remaining'));
        self::assertFalse($response->getData(true)['success']);
    }
}
