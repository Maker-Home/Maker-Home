<?php

declare(strict_types=1);

namespace Tests\Support\Hooks;

use App\Contracts\Hooks\OutboundHttp;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Hooks\OutboundResponse;
use App\Support\Refusal;

/**
 * The call out for tests: it keeps every call, refuses the addresses the test names, and answers each
 * call to an address with the next answer the test gave for it, or 204 once they run out; a fetch is
 * answered with the body the test serves at the address, or 404. Nothing leaves the process.
 */
final class FakeOutboundHttp implements OutboundHttp
{
    /** @var list<array{address: string, body: string, headers: array<string, string>}> Every call, in order. */
    public array $calls = [];

    /** @var list<string> Every address fetched, in order. */
    public array $fetched = [];

    /** @var array<string, OutboundResponse> What a fetch of each address is answered with. */
    private array $served = [];

    /** @var array<string, list<OutboundResponse>> The answers still to give, by address, in order. */
    private array $answers = [];

    /** @var list<string> The addresses refused. */
    private array $refused = [];

    /** @var array<string, \Throwable> What a call to each address throws, until the test stops it. */
    private array $throws = [];

    /**
     * Answer the next calls to an address with these, in order.
     *
     * @param  string  $address  The address.
     * @param  OutboundResponse  ...$answers  The answers.
     */
    public function answer(string $address, OutboundResponse ...$answers): void
    {
        $this->answers[$address] = [...$this->answers[$address] ?? [], ...array_values($answers)];
    }

    /**
     * Answer every fetch of an address with a body, from now on.
     *
     * @param  string  $address  The address.
     * @param  string  $body  The body.
     * @param  int  $status  The status.
     */
    public function serve(string $address, string $body, int $status = 200): void
    {
        $this->served[$address] = new OutboundResponse($status, null, $body);
    }

    /**
     * Answer every fetch of an address with an answer the test made, such as one that never came, from now
     * on.
     *
     * @param  string  $address  The address.
     * @param  OutboundResponse  $answer  The answer.
     */
    public function serveAnswer(string $address, OutboundResponse $answer): void
    {
        $this->served[$address] = $answer;
    }

    /**
     * The calls made to one address, in order.
     *
     * @param  string  $address  The address.
     * @return list<array{address: string, body: string, headers: array<string, string>}>
     */
    public function callsTo(string $address): array
    {
        return array_values(array_filter($this->calls, static fn (array $call): bool => $call['address'] === $address));
    }

    /**
     * Refuse an address from now on.
     *
     * @param  string  $address  The address.
     */
    public function refuse(string $address): void
    {
        $this->refused[] = $address;
    }

    /**
     * Throw on every call to an address from now on, as a call out that fails in a way nobody foresaw;
     * null stops it.
     *
     * @param  string  $address  The address.
     * @param  ?\Throwable  $failure  What each call throws.
     */
    public function throwOn(string $address, ?\Throwable $failure): void
    {
        if ($failure === null) {
            unset($this->throws[$address]);
        } else {
            $this->throws[$address] = $failure;
        }
    }

    /**
     * Whether the address may be called.
     *
     * @param  string  $address  The address.
     */
    #[\Override]
    public function check(string $address): true|Refusal
    {
        return in_array($address, $this->refused, true)
            ? new Refusal(RefusalCode::AddressRefused, 'The server may not call this address.', 'Refused by the test.', ['address' => 'Refused by the test.'])
            : true;
    }

    /**
     * Keep the call and give the next answer, or throw what the test said.
     *
     * @param  string  $address  The address.
     * @param  string  $body  The body.
     * @param  array<string, string>  $headers  The headers.
     *
     * @throws \Throwable What the test said a call to the address throws.
     */
    #[\Override]
    public function post(string $address, string $body, array $headers): OutboundResponse|Refusal
    {
        $checked = $this->check($address);
        if ($checked instanceof Refusal) {
            return $checked;
        }
        $this->calls[] = ['address' => $address, 'body' => $body, 'headers' => $headers];
        if (isset($this->throws[$address])) {
            throw $this->throws[$address];
        }

        $answers = $this->answers[$address] ?? [];
        $answer = array_shift($answers);
        $this->answers[$address] = $answers;

        return $answer ?? new OutboundResponse(204);
    }

    /**
     * Keep the fetch and answer it with what the test serves there.
     *
     * @param  string  $address  The address.
     * @param  array<string, string>  $headers  The headers.
     *
     * @throws \Throwable What the test said a call to the address throws.
     */
    #[\Override]
    public function get(string $address, array $headers = []): OutboundResponse|Refusal
    {
        $checked = $this->check($address);
        if ($checked instanceof Refusal) {
            return $checked;
        }
        $this->fetched[] = $address;
        if (isset($this->throws[$address])) {
            throw $this->throws[$address];
        }

        return $this->served[$address] ?? new OutboundResponse(404, null, '');
    }
}
