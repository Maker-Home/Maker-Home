<?php

declare(strict_types=1);

namespace Tests\Support\Hooks;

use App\Contracts\Hooks\BuildingHttp;
use App\Support\Hooks\OutboundAnswer;
use App\Support\Refusal;

/**
 * The call into the building for tests: it keeps every call and answers each with the next answer the test
 * gave, or 204 once they run out; it refuses nothing, so the sender's own rules are what a test sees. Nothing
 * leaves the process.
 */
final class FakeBuildingHttp implements BuildingHttp
{
    /** @var list<array{address: string, body: string, headers: array<string, string>, seconds: int}> Every call, in order. */
    public array $calls = [];

    /** @var list<OutboundAnswer> The answers still to give, in order. */
    private array $answers = [];

    /**
     * Answer the next calls with these, in order.
     *
     * @param  OutboundAnswer  ...$answers  The answers.
     */
    public function answer(OutboundAnswer ...$answers): void
    {
        $this->answers = [...$this->answers, ...array_values($answers)];
    }

    /**
     * Every address passes.
     *
     * @param  string  $address  The address.
     */
    #[\Override]
    public function check(string $address): true|Refusal
    {
        return true;
    }

    /**
     * Keep the call and give the next answer.
     *
     * @param  string  $address  The address.
     * @param  string  $body  The body.
     * @param  array<string, string>  $headers  The headers.
     * @param  int  $seconds  How long the whole call may take.
     */
    #[\Override]
    public function post(string $address, string $body, array $headers, int $seconds = 3): OutboundAnswer
    {
        $this->calls[] = ['address' => $address, 'body' => $body, 'headers' => $headers, 'seconds' => $seconds];

        return array_shift($this->answers) ?? new OutboundAnswer(204, null);
    }
}
