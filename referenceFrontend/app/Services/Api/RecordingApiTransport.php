<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiTransport;
use App\ApiClient\OperationReauthentications;
use App\ApiClient\PendingCall;
use App\Http\Middleware\TraceRequest;
use App\Support\Api\ApiCallMasking;
use App\Support\Api\ApiCallRecord;
use App\Support\Api\ServerTiming;
use Illuminate\Http\Client\Response;

/**
 * The one recorder of the development bar (docs/design.md D236, R571): it stands between the generated
 * client and the transport, passes every call on unchanged, and writes what
 * the bar shows of it to the request's {@see ApiCallLog}.
 *
 * What it keeps holds no secret and no body: the path with its own ids, the query's names and never their
 * values, the status, a refusal's code read from the answer's envelope, the time taken, and the server's
 * id for the call from the answer's `MH-Request-Id`, and the server's account of its time from the answer's
 * `Server-Timing` ({@see ServerTiming}). No header that was sent is read. The operation's id
 * is the name of the client's method that made the call, read from the stack without its arguments, and
 * kept only where the contract has an operation of that name.
 *
 * Where the request keeps calls to be opened (docs/design.md section 5.4), it also writes what the bar opens of the call:
 * the request and the response whole, each masked so that no credential is kept ({@see ApiCallMasking}).
 * The headers of the request are those that went out, as the answer's record of its transfer gives
 * them, and where the answer has none (one the frontend made itself) the operation's own.
 *
 * A round of reads sent together ({@see sendTogether()}) is wrapped whole, so a call the transport sent
 * again after a renewal is recorded once. Each call of it is recorded with its operation's id from the
 * pending call, its own time from its answer's record of the transfer (0 ms for a call not made), and its
 * round: the round's number in the request, how many calls it sent, and how long the page waited for it.
 *
 * Each call is recorded with when it went out, from the request's start: a call sent alone when it is
 * handed to the transport, and a call of a round when the pool sent it, as the transport noted it
 * ({@see ApiCallStarts}); a call of a round that was not sent has none.
 */
final readonly class RecordingApiTransport implements ApiTransport
{
    /**
     * @param  ApiTransport  $inner  The transport that makes the call.
     * @param  ApiCallLog  $log  Where the call is written.
     * @param  ApiCallStarts  $starts  When each call of a round went out, as the transport noted it.
     */
    public function __construct(
        private ApiTransport $inner,
        private ApiCallLog $log,
        private ApiCallStarts $starts,
    ) {}

    /**
     * Send one call through the inner transport, and record it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, with each id in place.
     * @param  array<string, string>  $query  The query's fields.
     * @param  array<string, mixed>|string|null  $body  A JSON body, an opaque body, or null for none.
     * @param  array<string, string>  $headers  The operation's headers and markers.
     */
    #[\Override]
    public function send(string $method, string $path, array $query, #[\SensitiveParameter] array|string|null $body, array $headers): Response
    {
        $startedAt = microtime(true);
        $started = hrtime(true);
        $response = $this->inner->send($method, $path, $query, $body, $headers);
        $milliseconds = intdiv(hrtime(true) - $started, 1_000_000);
        $requestId = $response->header(TraceRequest::HEADER);
        $operation = self::operation();
        $this->log->record(new ApiCallRecord(
            $operation,
            $method,
            $path,
            array_map(strval(...), array_keys($query)),
            $response->status(),
            self::refusalCode($response),
            $milliseconds,
            $requestId === '' ? null : $requestId,
            startedMilliseconds: $this->log->since($startedAt),
        )->timedBy(ServerTiming::read($response->header(ServerTiming::HEADER))), $this->log->keeping()
            ? ApiCallMasking::detail($operation, $method, $path, $query, $body, $headers, $response, $milliseconds, $this->log->bodyMostBytes())
            : null);

        return $response;
    }

    /**
     * Send a round of reads together through the inner transport, and record each call of it once.
     *
     * @param  array<array-key, PendingCall<mixed>>  $calls  The reads, each under its own key.
     * @return array<array-key, Response> Every key's answer.
     *
     * @throws \LogicException When the inner transport gives no answer for a call.
     */
    #[\Override]
    public function sendTogether(array $calls): array
    {
        $started = hrtime(true);
        $responses = $this->inner->sendTogether($calls);
        $waited = intdiv(hrtime(true) - $started, 1_000_000);
        $round = $this->log->nextRound();
        foreach ($calls as $key => $call) {
            $response = $responses[$key] ?? throw new \LogicException("The transport gave no answer for the call {$call->operationId}.");
            $transfer = $response->transferStats?->getTransferTime();
            $milliseconds = $transfer === null ? 0 : (int) round($transfer * 1000);
            $requestId = $response->header(TraceRequest::HEADER);
            $this->log->record(new ApiCallRecord(
                $call->operationId,
                'GET',
                $call->path,
                array_map(strval(...), array_keys($call->query)),
                $response->status(),
                self::refusalCode($response),
                $milliseconds,
                $requestId === '' ? null : $requestId,
                round: $round,
                roundSize: count($calls),
                roundMilliseconds: $waited,
                startedMilliseconds: $this->log->since($this->starts->at($key)),
            )->timedBy(ServerTiming::read($response->header(ServerTiming::HEADER))), $this->log->keeping()
                ? ApiCallMasking::detail($call->operationId, 'GET', $call->path, $call->query, null, $call->headers, $response, $milliseconds, $this->log->bodyMostBytes())
                : null);
        }

        return $responses;
    }

    /**
     * The id of the operation being called: the name of the generated client's method on the stack.
     *
     * @return string Empty where no method of the client made the call, or the contract has none of that name.
     */
    private static function operation(): string
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 6) as $frame) {
            if (($frame['class'] ?? null) !== ApiClient::class) {
                continue;
            }
            try {
                OperationReauthentications::of($frame['function']);
            } catch (\OutOfBoundsException) {
                return '';
            }

            return $frame['function'];
        }

        return '';
    }

    /**
     * The refusal's code of an answer in the API's envelope.
     *
     * @param  Response  $response  The answer.
     * @return ?string Null for a success, or an answer that is not the envelope.
     */
    private static function refusalCode(Response $response): ?string
    {
        if ($response->successful()) {
            return null;
        }
        $body = json_decode($response->body(), true);
        $code = is_array($body) && is_array($body['error'] ?? null) ? ($body['error']['code'] ?? null) : null;

        return is_string($code) ? $code : null;
    }
}
