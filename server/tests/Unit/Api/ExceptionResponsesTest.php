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
        $this->assertAnswer(503, 'unavailable', $this->answer(new HttpException(503)));
    }

    public function test_a_request_too_large_is_request_too_large(): void
    {
        $this->assertAnswer(413, 'requestTooLarge', $this->answer(new PostTooLargeException));
    }

    public function test_anything_else_unexpected_is_unexpected_and_says_nothing_of_it(): void
    {
        $answer = $this->answer(new \RuntimeException('The disk is full at /var/lib.'));

        $this->assertAnswer(500, 'unexpected', $answer);
        $this->assertStringNotContainsString('disk', (string) $answer?->getContent());
    }

    public function test_a_request_that_is_not_to_the_api_is_not_answered_here(): void
    {
        $this->assertNull((new ExceptionResponses(new TransactionTry))->answer(new \RuntimeException('Failed.'), Request::create('/signIn')));
    }

    /**
     * The answer to an exception thrown by a call to the API.
     *
     * @param  \Throwable  $exception  What was thrown.
     */
    private function answer(\Throwable $exception): ?Response
    {
        return (new ExceptionResponses(new TransactionTry))->answer($exception, Request::create('/api/v1/sample', 'POST'));
    }

    /**
     * An answer has the status and the envelope's code.
     *
     * @param  int  $status  The status expected.
     * @param  string  $code  The code expected in `error.code`.
     * @param  ?Response  $answer  The answer.
     */
    private function assertAnswer(int $status, string $code, ?Response $answer): void
    {
        $this->assertNotNull($answer);
        $this->assertSame($status, $answer->getStatusCode());
        $body = json_decode((string) $answer->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($body);
        $this->assertSame($code, $body['error']['code'] ?? null);
    }
}
