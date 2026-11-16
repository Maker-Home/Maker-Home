<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiTransport;
use App\ApiClient\OperationReauthentications;
use App\Http\Middleware\TraceRequest;
use App\Support\Api\ApiCallMasking;
use App\Support\Api\ApiCallRecord;
use Illuminate\Http\Client\Response;

/**
 * The one recorder of the development bar (docs/design.md D236, R571): it stands between the generated
 * client and the transport on a development site alone, passes every call on unchanged, and writes what
 * the bar shows of it to the request's {@see ApiCallLog}.
 *
 * What it keeps holds no secret and no body: the path with its own ids, the query's names and never their
 * values, the status, a refusal's code read from the answer's envelope, the time taken, and the server's
 * id for the call from the answer's `MH-Request-Id`. No header that was sent is read. The operation's id
 * is the name of the client's method that made the call, read from the stack without its arguments, and
 * kept only where the contract has an operation of that name.
 *
 * Where the request keeps calls to be opened (D275, R665), it also writes what the bar opens of the call:
 * the request and the response whole, each masked so that no credential is kept ({@see ApiCallMasking}).
 * The headers of the request are those that went out, as the answer's record of its transfer gives
 * them, and where the answer has none (one the frontend made itself) the operation's own.
 */
final readonly class RecordingApiTransport implements ApiTransport
{
    /**
     * @param  ApiTransport  $inner  The transport that makes the call.
     * @param  ApiCallLog  $log  Where the call is written.
     */
    public function __construct(
        private ApiTransport $inner,
        private ApiCallLog $log,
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
        $started = hrtime(true);
        $answer = $this->inner->send($method, $path, $query, $body, $headers);
        $milliseconds = intdiv(hrtime(true) - $started, 1_000_000);
        $requestId = $answer->header(TraceRequest::HEADER);
        $operation = self::operation();
        $this->log->record(new ApiCallRecord(
            $operation,
            $method,
            $path,
            array_map(strval(...), array_keys($query)),
            $answer->status(),
            self::refusalCode($answer),
            $milliseconds,
            $requestId === '' ? null : $requestId,
        ), $this->log->keeping()
            ? ApiCallMasking::detail($operation, $method, $path, $query, $body, $headers, $answer, $milliseconds, $this->log->bodyMostBytes())
            : null);

        return $answer;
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
     * @param  Response  $answer  The answer.
     * @return ?string Null for a success, or an answer that is not the envelope.
     */
    private static function refusalCode(Response $answer): ?string
    {
        if ($answer->successful()) {
            return null;
        }
        $body = json_decode($answer->body(), true);
        $code = is_array($body) && is_array($body['error'] ?? null) ? ($body['error']['code'] ?? null) : null;

        return is_string($code) ? $code : null;
    }
}
