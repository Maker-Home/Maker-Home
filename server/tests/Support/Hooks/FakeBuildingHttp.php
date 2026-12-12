<?php

declare(strict_types=1);

namespace Tests\Support\Hooks;

use App\Contracts\Hooks\BuildingHttp;
use App\Support\Hooks\OutboundResponse;
use App\Support\Refusal;

/**
 * The call into the building for tests: it keeps every call and answers each with the next answer the test
 * gave, or 204 once they run out, or a POST by the listener a test sets; it refuses nothing, so the sender's own rules are what a test sees. Nothing
 * leaves the process.
 */
final class FakeBuildingHttp implements BuildingHttp
{
    /** @var list<array{method: string, address: string, body: string, headers: array<string, string>, seconds: int}> Every call, in order. */
    public array $calls = [];

    /** @var ?\Closure(string, string): OutboundResponse What answers a POST in place of the answers given: it is given the address and the body. */
    public ?\Closure $listener = null;

    /** @var list<OutboundResponse> The answers still to give, in order. */
    private array $responses = [];

    /**
     * Answer the next calls with these, in order.
     *
     * @param  OutboundResponse  ...$responses  The answers.
     */
    public function respond(OutboundResponse ...$responses): void
    {
        $this->responses = [...$this->responses, ...array_values($responses)];
    }

    /**
     * Every address passes.
     *
     * @param  string  $url  The address.
     */
    #[\Override]
    public function check(string $url): true|Refusal
    {
        return true;
    }

    /**
     * Keep the call and give the next answer.
     *
     * @param  string  $url  The address.
     * @param  string  $body  The body.
     * @param  array<string, string>  $headers  The headers.
     * @param  int  $seconds  How long the whole call may take.
     */
    #[\Override]
    public function post(string $url, string $body, array $headers, int $seconds = 3): OutboundResponse
    {
        $this->calls[] = ['method' => 'POST', 'address' => $url, 'body' => $body, 'headers' => $headers, 'seconds' => $seconds];

        return $this->listener !== null ? ($this->listener)($url, $body) : array_shift($this->responses) ?? new OutboundResponse(204, null);
    }

    /**
     * Keep the call and give the next answer.
     *
     * @param  string  $url  The address.
     * @param  int  $seconds  How long the whole call may take.
     */
    #[\Override]
    public function get(string $url, int $seconds): OutboundResponse
    {
        $this->calls[] = ['method' => 'GET', 'address' => $url, 'body' => '', 'headers' => [], 'seconds' => $seconds];

        return array_shift($this->responses) ?? new OutboundResponse(204, null);
    }
}
