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
    private array $responses = [];

    /** @var list<string> The addresses refused. */
    private array $refused = [];

    /** @var array<string, \Throwable> What a call to each address throws, until the test stops it. */
    private array $throws = [];

    /**
     * Answer the next calls to an address with these, in order.
     *
     * @param  string  $url  The address.
     * @param  OutboundResponse  ...$responses  The answers.
     */
    public function respond(string $url, OutboundResponse ...$responses): void
    {
        $this->responses[$url] = [...$this->responses[$url] ?? [], ...array_values($responses)];
    }

    /**
     * Answer every fetch of an address with a body, from now on.
     *
     * @param  string  $url  The address.
     * @param  string  $body  The body.
     * @param  int  $status  The status.
     */
    public function serve(string $url, string $body, int $status = 200): void
    {
        $this->served[$url] = new OutboundResponse($status, null, $body);
    }

    /**
     * Answer every fetch of an address with an answer the test made, such as one that never came, from now
     * on.
     *
     * @param  string  $url  The address.
     * @param  OutboundResponse  $response  The answer.
     */
    public function serveResponse(string $url, OutboundResponse $response): void
    {
        $this->served[$url] = $response;
    }

    /**
     * The calls made to one address, in order.
     *
     * @param  string  $url  The address.
     * @return list<array{address: string, body: string, headers: array<string, string>}>
     */
    public function callsTo(string $url): array
    {
        return array_values(array_filter($this->calls, static fn (array $call): bool => $call['address'] === $url));
    }

    /**
     * Refuse an address from now on.
     *
     * @param  string  $url  The address.
     */
    public function refuse(string $url): void
    {
        $this->refused[] = $url;
    }

    /**
     * Throw on every call to an address from now on, as a call out that fails in a way nobody foresaw;
     * null stops it.
     *
     * @param  string  $url  The address.
     * @param  ?\Throwable  $failure  What each call throws.
     */
    public function throwOn(string $url, ?\Throwable $failure): void
    {
        if ($failure === null) {
            unset($this->throws[$url]);
        } else {
            $this->throws[$url] = $failure;
        }
    }

    /**
     * Whether the address may be called.
     *
     * @param  string  $url  The address.
     */
    #[\Override]
    public function check(string $url): true|Refusal
    {
        return in_array($url, $this->refused, true)
            ? new Refusal(RefusalCode::AddressRefused, 'The server may not call this address.', 'Refused by the test.', ['address' => 'Refused by the test.'])
            : true;
    }

    /**
     * Keep the call and give the next answer, or throw what the test said.
     *
     * @param  string  $url  The address.
     * @param  string  $body  The body.
     * @param  array<string, string>  $headers  The headers.
     *
     * @throws \Throwable What the test said a call to the address throws.
     */
    #[\Override]
    public function post(string $url, string $body, array $headers): OutboundResponse|Refusal
    {
        $checked = $this->check($url);
        if ($checked instanceof Refusal) {
            return $checked;
        }
        $this->calls[] = ['address' => $url, 'body' => $body, 'headers' => $headers];
        if (isset($this->throws[$url])) {
            throw $this->throws[$url];
        }

        $responses = $this->responses[$url] ?? [];
        $response = array_shift($responses);
        $this->responses[$url] = $responses;

        return $response ?? new OutboundResponse(204);
    }

    /**
     * Keep the fetch and answer it with what the test serves there.
     *
     * @param  string  $url  The address.
     * @param  array<string, string>  $headers  The headers.
     *
     * @throws \Throwable What the test said a call to the address throws.
     */
    #[\Override]
    public function get(string $url, array $headers = []): OutboundResponse|Refusal
    {
        $checked = $this->check($url);
        if ($checked instanceof Refusal) {
            return $checked;
        }
        $this->fetched[] = $url;
        if (isset($this->throws[$url])) {
            throw $this->throws[$url];
        }

        return $this->served[$url] ?? new OutboundResponse(404, null, '');
    }
}
