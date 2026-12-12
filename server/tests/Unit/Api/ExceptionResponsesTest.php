<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Support\Api\ExceptionResponses;
use App\Support\Database\TransactionTry;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Laravel's exceptions leave the API in the one envelope, each with its catalogue code and status, and a
 * request that is not to the API keeps Laravel's own answer.
 */
final class ExceptionResponsesTest extends TestCase
{
    public function test_maintenance_is_unavailable(): void
    {
        $this->assertResponse(503, 'unavailable', $this->render(new HttpException(503)));
    }

    public function test_a_request_too_large_is_request_too_large(): void
    {
        $this->assertResponse(413, 'requestTooLarge', $this->render(new PostTooLargeException));
    }

    public function test_anything_else_unexpected_is_unexpected_and_says_nothing_of_it(): void
    {
        $response = $this->render(new \RuntimeException('The disk is full at /var/lib.'));

        $this->assertResponse(500, 'unexpected', $response);
        $this->assertStringNotContainsString('disk', (string) $response?->getContent());
    }

    public function test_a_request_that_is_not_to_the_api_is_not_answered_here(): void
    {
        $this->assertNull((new ExceptionResponses(new TransactionTry))->render(new \RuntimeException('Failed.'), Request::create('/signIn')));
    }

    /**
     * The answer to an exception thrown by a call to the API.
     *
     * @param  \Throwable  $exception  What was thrown.
     */
    private function render(\Throwable $exception): ?Response
    {
        return (new ExceptionResponses(new TransactionTry))->render($exception, Request::create('/api/v1/sample', 'POST'));
    }

    /**
     * An answer has the status and the envelope's code.
     *
     * @param  int  $status  The status expected.
     * @param  string  $code  The code expected in `error.code`.
     * @param  ?Response  $response  The answer.
     */
    private function assertResponse(int $status, string $code, ?Response $response): void
    {
        $this->assertNotNull($response);
        $this->assertSame($status, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($body);
        $this->assertSame($code, $body['error']['code'] ?? null);
    }
}
