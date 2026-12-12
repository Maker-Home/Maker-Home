<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Middleware\LimitRequestSize;
use App\Support\Api\RefusalResponse;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\StaticSettings;

/**
 * A request larger than the setting allows is refused as too large, and one within it goes on.
 */
final class LimitRequestSizeTest extends TestCase
{
    public function test_a_request_over_the_limit_is_refused_as_too_large(): void
    {
        $limit = new LimitRequestSize(new StaticSettings([LimitRequestSize::SETTING => 8]));
        $request = Request::create('/api/v1/sample', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"name":"too long"}');

        $response = $limit->handle($request, static fn (Request $request): Response => new Response('passed'));

        $this->assertInstanceOf(RefusalResponse::class, $response);
        $this->assertSame(RefusalCode::RequestTooLarge, $response->refusal->code);
        $this->assertSame(413, $response->getStatusCode());
        $this->assertStringContainsString('8 bytes at most', $response->refusal->devMessage);
    }

    public function test_a_request_within_the_limit_goes_on(): void
    {
        $limit = new LimitRequestSize(new StaticSettings([LimitRequestSize::SETTING => 64]));
        $request = Request::create('/api/v1/sample', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"name":"short"}');

        $this->assertSame('passed', (string) $limit->handle($request, static fn (Request $request): Response => new Response('passed'))->getContent());
    }
}
