<?php

declare(strict_types=1);

namespace Tests\Support\Search;

use App\Contracts\OwnServiceHttp;
use App\Enums\Integrations\HttpMethod;
use App\Support\Integrations\OwnServiceResponse;
use App\Support\Refusal;

/**
 * The engine as its own documentation shows its answers, written by hand, in place of the one way to it:
 * every call is kept as it would go on the wire, and each is answered with the next answer recorded for
 * its method and path, the last of them again once the others are used. A call nothing is recorded for
 * throws, so a test sees the call it did not expect. Nothing leaves the process.
 */
final class RecordedTypesense implements OwnServiceHttp
{
    /** The engine's address in the tests. */
    public const string ADDRESS = 'http://search.test:8108';

    /** @var list<array{method: HttpMethod, address: string, path: string, query: array<int|string, mixed>, headers: array<string, string>, body: ?string, seconds: int}> Every call, in order. */
    public array $calls = [];

    /** @var array<string, list<OwnServiceResponse|Refusal>> The answers waiting, by method and path. */
    private array $answers = [];

    /**
     * Record the answers to a method and path, in order.
     *
     * @param  HttpMethod  $method  The method.
     * @param  string  $path  The path, without its query.
     * @param  OwnServiceResponse|Refusal  ...$answers  The answers.
     */
    public function answer(HttpMethod $method, string $path, OwnServiceResponse|Refusal ...$answers): self
    {
        $this->answers[$method->value.' '.$path] = array_values($answers);

        return $this;
    }

    /**
     * An answer with a JSON body.
     *
     * @param  int  $status  The status.
     * @param  array<mixed>  $body  The body.
     */
    public static function json(int $status, array $body): OwnServiceResponse
    {
        return new OwnServiceResponse($status, null, json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /**
     * An answer of JSON lines, as the import and the export give.
     *
     * @param  list<array<mixed>>  $lines  The lines.
     */
    public static function lines(array $lines): OwnServiceResponse
    {
        return new OwnServiceResponse(200, null, implode("\n", array_map(static fn (array $line): string => json_encode($line, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $lines)));
    }

    /**
     * The calls made to a method and path, in order.
     *
     * @param  HttpMethod  $method  The method.
     * @param  string  $path  The path, without its query.
     * @return list<array{method: HttpMethod, address: string, path: string, query: array<int|string, mixed>, headers: array<string, string>, body: ?string, seconds: int}>
     */
    public function callsTo(HttpMethod $method, string $path): array
    {
        return array_values(array_filter($this->calls, static fn (array $call): bool => $call['method'] === $method && $call['path'] === $path));
    }

    /**
     * Every address is one of the system's own here.
     *
     * @param  string  $address  The address.
     */
    #[\Override]
    public function check(string $address): true|Refusal
    {
        return true;
    }

    /**
     * Keep the call and give the next answer recorded for it.
     *
     * @param  HttpMethod  $method  The method.
     * @param  string  $address  The address.
     * @param  array<string, string>  $headers  The headers.
     * @param  ?string  $body  The body.
     * @param  int  $timeoutSeconds  The time limit.
     *
     * @throws \LogicException When nothing is recorded for the call.
     */
    #[\Override]
    public function send(HttpMethod $method, string $address, array $headers = [], ?string $body = null, int $timeoutSeconds = 10): OwnServiceResponse|Refusal
    {
        $path = (string) parse_url($address, PHP_URL_PATH);
        parse_str((string) parse_url($address, PHP_URL_QUERY), $query);
        $this->calls[] = ['method' => $method, 'address' => $address, 'path' => $path, 'query' => $query, 'headers' => $headers, 'body' => $body, 'seconds' => $timeoutSeconds];
        $key = $method->value.' '.$path;
        $waiting = $this->answers[$key] ?? [];
        if ($waiting === []) {
            throw new \LogicException("Nothing is recorded for {$key}.");
        }
        if (count($waiting) > 1) {
            array_shift($this->answers[$key]);
        }

        return $waiting[0];
    }
}
