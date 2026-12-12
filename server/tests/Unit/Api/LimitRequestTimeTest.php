<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Http\Middleware\LimitRequestTime;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\RecordingRequestTimeLimit;
use Tests\Support\StaticSettings;

/**
 * Every request is limited to the setting's seconds: a value stored past the greatest is read as the
 * greatest, one below a second as one second, and the request goes on.
 */
final class LimitRequestTimeTest extends TestCase
{
    public function test_a_value_stored_past_the_greatest_limits_the_request_to_the_greatest(): void
    {
        $this->assertSame([LimitRequestTime::GREATEST_SECONDS], $this->limitsFor(120));
        $this->assertSame(30, LimitRequestTime::GREATEST_SECONDS, 'The greatest stays below the frontend\'s wait for the token address.');
    }

    public function test_a_value_below_one_second_limits_the_request_to_one_second(): void
    {
        $this->assertSame([1], $this->limitsFor(0));
    }

    public function test_a_value_within_its_bounds_is_the_limit_and_the_request_goes_on(): void
    {
        $this->assertSame([20], $this->limitsFor(20));
    }

    /**
     * The limits the middleware sets for one request with the setting stored as given.
     *
     * @param  int  $stored  The setting's stored value.
     * @return list<int>
     */
    private function limitsFor(int $stored): array
    {
        $limit = new RecordingRequestTimeLimit;
        $middleware = new LimitRequestTime($limit, new StaticSettings([LimitRequestTime::SETTING => $stored]));

        $response = $middleware->handle(Request::create('/api/v1/sample'), static fn (Request $request): Response => new Response('passed'));

        $this->assertSame('passed', (string) $response->getContent());

        return $limit->given;
    }
}
