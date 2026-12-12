<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\System\HealthStatus;
use App\Services\System\Health;
use App\Support\Audit\RecordGone;
use App\Support\Database\ConcurrencyFailure;
use App\Support\Database\TransactionTry;
use App\Support\Refusal;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Laravel's own exceptions as the API's one envelope, in one place (docs/design.md API-3): a failed
 * validation is malformed, an unknown path or method is not found, a record another caller removed
 * while the request was writing it ({@see RecordGone}) is not found, too many requests is over the limit
 * with the time to wait, a request too large is `requestTooLarge` (413), maintenance is `unavailable`
 * (503), a write the database stopped for a deadlock or a serialization failure that running it again did
 * not get done, or a wait for a lock that ran out, is `unavailable` (503) with the seconds to wait (API-28),
 * only where its transaction was rolled back whole: a failure of work run once the database committed, whatever
 * it holds, is `unexpected`, since the write stands and sending it again would make it twice,
 * and anything else unexpected is `unexpected` (500), a failure that says nothing of what went
 * wrong. Laravel has already logged an unexpected one, with the request id.
 *
 * Only a request under `/api/` is answered here; a sign-in page keeps Laravel's own pages. The health
 * address is the one exception within it (OPS-4): a failure that is not the caller's doing, a database
 * that does not answer in any step of the layer among them, or maintenance, is answered as the address's
 * own failing answer, so a monitor reads that the server is failing from the address itself.
 */
final readonly class ExceptionResponses
{
    /**
     * @param  TransactionTry  $tries  Whether work after the call's commit failed.
     */
    public function __construct(private TransactionTry $tries) {}

    /**
     * The answer to a request that ended in an exception.
     *
     * @param  \Throwable  $exception  What was thrown, as Laravel's handler has prepared it.
     * @param  Request  $request  The request.
     * @return ?Response Null for a request that is not to the API.
     */
    public function answer(\Throwable $exception, Request $request): ?Response
    {
        if (! $request->is('api', 'api/*')) {
            return null;
        }
        if ($exception instanceof ValidationException) {
            return new RefusalResponse(StandardRefusals::invalidArgument($this->fields($exception)));
        }
        if ($exception instanceof AuthenticationException) {
            return new RefusalResponse(StandardRefusals::noCredential());
        }
        if ($exception instanceof RecordGone) {
            return new RefusalResponse(StandardRefusals::notFound());
        }
        $failing = ! $exception instanceof HttpExceptionInterface || $exception->getStatusCode() >= 500;
        if ($failing && $request->is(Health::ADDRESS)) {
            $answer = new JsonResponse(['status' => HealthStatus::Failing->value]);
            NoStoreHeaders::apply($answer);

            return $answer;
        }
        $stopped = ConcurrencyFailure::sqlStateOf($exception) !== null || ConcurrencyFailure::isLockTimeout($exception);
        if ($stopped && ! $this->tries->failedAfterCommit()) {
            return new RefusalResponse(StandardRefusals::busy(), ['Retry-After' => (string) ConcurrencyFailure::RETRY_AFTER_SECONDS]);
        }
        if (! $exception instanceof HttpExceptionInterface) {
            return new FailureResponse;
        }

        return match ($exception->getStatusCode()) {
            400, 414, 415, 422 => new RefusalResponse(StandardRefusals::invalidArgument()),
            413 => new RefusalResponse(StandardRefusals::requestTooLarge()),
            401 => new RefusalResponse(StandardRefusals::noCredential()),
            403 => new RefusalResponse(new Refusal(RefusalCode::PermissionMissing, 'You do not have permission to do that.', 'The caller may not use the operation.')),
            404, 405 => new RefusalResponse(new Refusal(RefusalCode::NotFound, 'That was not found.', 'No operation, or no record that this credential can reach, is at that method and path.')),
            429 => new RefusalResponse(StandardRefusals::overLimit(), $this->retryAfter($exception)),
            503 => new FailureResponse(503),
            default => new FailureResponse,
        };
    }

    /**
     * Each field at fault, with the first thing wrong with it.
     *
     * @param  ValidationException  $exception  The failed validation.
     * @return array<string, string>
     */
    private function fields(ValidationException $exception): array
    {
        $fields = [];
        foreach ($exception->errors() as $field => $messages) {
            $fields[(string) $field] = (string) ($messages[0] ?? 'Not right.');
        }

        return $fields;
    }

    /**
     * The `Retry-After` header the limiter set.
     *
     * @param  HttpExceptionInterface  $exception  The throttle's exception.
     * @return array<string, string>
     */
    private function retryAfter(HttpExceptionInterface $exception): array
    {
        $headers = array_change_key_case($exception->getHeaders(), CASE_LOWER);

        return isset($headers['retry-after']) ? ['Retry-After' => (string) $headers['retry-after']] : [];
    }
}
