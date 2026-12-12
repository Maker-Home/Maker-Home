<?php

declare(strict_types=1);

namespace Tests\Unit\TestSupport;

use App\ApiClient\ApiTransport;
use App\Services\Api\BrowserHandle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\FakeApiTransport;
use Tests\Support\RoutedApiTransport;
use Tests\Support\ScriptedApi;
use Tests\Support\ScriptedApiTransport;

/**
 * The four test transports answer a scripted header as the server's answer carries it (docs/design.md
 * API-16, D199): on a call marked first-party the browser's handle is recorded as sent and the one the
 * answer gives replaces it in the holder, refusal or not; a call not so marked sends none and keeps
 * none; a handle not of the server's shape is not kept; an answer scripted the old way carries no header.
 */
final class ScriptedTransportsTest extends TestCase
{
    /** The operation every case calls. */
    private const string PATH = '/api/v1/health';

    /** The handle the browser arrives with. */
    private const string HANDLE = 'aBrowserHandleOfFortyLettersAndDigits123';

    /** The handle an answer gives. */
    private const string OTHER_HANDLE = 'anotherBrowserHandleOfFortyLettersAnd456';

    /** The headers of a call the generated client marks first-party. */
    private const array FIRST_PARTY = [ApiTransport::FIRST_PARTY => '1'];

    /** A health answer the contract gives. */
    private const array HEALTHY = ['etag' => '"r87461f1ff812a57cc506a5745078d740"', 'status' => 'ok'];

    /**
     * Each transport, scripted with one answer carrying headers, and how to read the headers its first
     * call was recorded with.
     *
     * @return array<string, array{\Closure(BrowserHandle, int, array<string, mixed>, array<string, string>): array{0: ApiTransport, 1: \Closure(): array<string, string>}}>
     */
    public static function transports(): array
    {
        return [
            'ScriptedApi' => [static function (BrowserHandle $handle, int $status, array $body, array $headers): array {
                $transport = (new ScriptedApi)->keepingHandlesIn($handle)->respondWithHeaders('GET', self::PATH, $status, $body, $headers);

                return [$transport, static fn (): array => $transport->calls[0]['headers']];
            }],
            'ScriptedApiTransport' => [static function (BrowserHandle $handle, int $status, array $body, array $headers): array {
                $transport = (new ScriptedApiTransport)->keepingHandlesIn($handle)->respondWithHeaders('GET', self::PATH, $status, $body, $headers);

                return [$transport, static fn (): array => $transport->calls[0]['headers']];
            }],
            'RoutedApiTransport' => [static function (BrowserHandle $handle, int $status, array $body, array $headers): array {
                $transport = (new RoutedApiTransport)->keepingHandlesIn($handle)->respondWithHeaders('GET', self::PATH, $status, $body, $headers);

                return [$transport, static fn (): array => $transport->calls[0]['headers']];
            }],
            'FakeApiTransport' => [static function (BrowserHandle $handle, int $status, array $body, array $headers): array {
                $transport = (new FakeApiTransport([[$status, (string) json_encode($body, JSON_THROW_ON_ERROR), $headers]]))->keepingHandlesIn($handle);

                return [$transport, static fn (): array => $transport->headers[0]];
            }],
        ];
    }

    /**
     * Each transport, scripted with one answer the way it was scripted before headers could be.
     *
     * @return array<string, array{\Closure(BrowserHandle): ApiTransport}>
     */
    public static function plainTransports(): array
    {
        return [
            'ScriptedApi' => [static fn (BrowserHandle $handle): ApiTransport => (new ScriptedApi)->keepingHandlesIn($handle)->respond('GET', self::PATH, 200, self::HEALTHY)],
            'ScriptedApiTransport' => [static fn (BrowserHandle $handle): ApiTransport => (new ScriptedApiTransport)->keepingHandlesIn($handle)->respond('GET', self::PATH, 200, self::HEALTHY)],
            'RoutedApiTransport' => [static fn (BrowserHandle $handle): ApiTransport => (new RoutedApiTransport)->keepingHandlesIn($handle)->respond('GET', self::PATH, 200, self::HEALTHY)],
            'FakeApiTransport' => [static fn (BrowserHandle $handle): ApiTransport => (new FakeApiTransport([[200, (string) json_encode(self::HEALTHY, JSON_THROW_ON_ERROR)]]))->keepingHandlesIn($handle)],
        ];
    }

    /**
     * @param  \Closure(BrowserHandle, int, array<string, mixed>, array<string, string>): array{0: ApiTransport, 1: \Closure(): array<string, string>}  $script
     */
    #[DataProvider('transports')]
    public function test_a_first_party_call_sends_the_handle_and_keeps_the_one_its_answer_gives(\Closure $script): void
    {
        $handle = self::arrivedWith(self::HANDLE);
        [$transport, $recorded] = $script($handle, 200, self::HEALTHY, ['MH-Browser-Session' => self::OTHER_HANDLE]);

        $response = $transport->send('GET', self::PATH, [], null, self::FIRST_PARTY);

        $this->assertSame(200, $response->status());
        $this->assertSame(self::HEALTHY, $response->json());
        $this->assertSame('application/json', $response->header('Content-Type'));
        $this->assertSame(self::OTHER_HANDLE, $response->header('MH-Browser-Session'));
        $this->assertSame([ApiTransport::FIRST_PARTY => '1', 'MH-Browser-Session' => self::HANDLE], $recorded());
        $this->assertSame(self::OTHER_HANDLE, $handle->current());
        $this->assertSame(self::OTHER_HANDLE, $handle->toWrite());
    }

    /**
     * @param  \Closure(BrowserHandle, int, array<string, mixed>, array<string, string>): array{0: ApiTransport, 1: \Closure(): array<string, string>}  $script
     */
    #[DataProvider('transports')]
    public function test_the_handle_a_refusal_gives_is_kept_too(\Closure $script): void
    {
        $handle = self::arrivedWith(null);
        [$transport, $recorded] = $script($handle, 503, A::refusal('unavailable'), ['MH-Browser-Session' => self::OTHER_HANDLE]);

        $response = $transport->send('GET', self::PATH, [], null, self::FIRST_PARTY);

        $this->assertSame(503, $response->status());
        $this->assertSame(self::FIRST_PARTY, $recorded(), 'A browser with no handle sends none.');
        $this->assertSame(self::OTHER_HANDLE, $handle->toWrite());
    }

    /**
     * @param  \Closure(BrowserHandle, int, array<string, mixed>, array<string, string>): array{0: ApiTransport, 1: \Closure(): array<string, string>}  $script
     */
    #[DataProvider('transports')]
    public function test_a_call_not_marked_first_party_sends_no_handle_and_keeps_none(\Closure $script): void
    {
        $handle = self::arrivedWith(self::HANDLE);
        [$transport, $recorded] = $script($handle, 200, self::HEALTHY, ['MH-Browser-Session' => self::OTHER_HANDLE]);

        $response = $transport->send('GET', self::PATH, [], null, []);

        $this->assertSame(self::OTHER_HANDLE, $response->header('MH-Browser-Session'));
        $this->assertSame([], $recorded());
        $this->assertSame(self::HANDLE, $handle->current());
        $this->assertNull($handle->toWrite());
    }

    /**
     * @param  \Closure(BrowserHandle, int, array<string, mixed>, array<string, string>): array{0: ApiTransport, 1: \Closure(): array<string, string>}  $script
     */
    #[DataProvider('transports')]
    public function test_a_handle_not_of_the_servers_shape_is_not_kept(\Closure $script): void
    {
        $handle = self::arrivedWith(self::HANDLE);
        [$transport] = $script($handle, 200, self::HEALTHY, ['MH-Browser-Session' => 'tooShort']);

        $transport->send('GET', self::PATH, [], null, self::FIRST_PARTY);

        $this->assertSame(self::HANDLE, $handle->current());
        $this->assertNull($handle->toWrite());
    }

    /**
     * @param  \Closure(BrowserHandle, int, array<string, mixed>, array<string, string>): array{0: ApiTransport, 1: \Closure(): array<string, string>}  $script
     */
    #[DataProvider('transports')]
    public function test_another_scripted_header_reaches_the_answer(\Closure $script): void
    {
        $handle = self::arrivedWith(null);
        [$transport] = $script($handle, 429, A::refusal('overLimit'), ['Retry-After' => '30']);

        $response = $transport->send('GET', self::PATH, [], null, self::FIRST_PARTY);

        $this->assertSame('30', $response->header('Retry-After'));
        $this->assertNull($handle->toWrite());
    }

    /**
     * @param  \Closure(BrowserHandle): ApiTransport  $script
     */
    #[DataProvider('plainTransports')]
    public function test_an_answer_scripted_without_headers_carries_only_its_content_type(\Closure $script): void
    {
        $handle = self::arrivedWith(self::HANDLE);

        $response = $script($handle)->send('GET', self::PATH, [], null, self::FIRST_PARTY);

        $this->assertSame(['Content-Type'], array_keys($response->headers()));
        $this->assertSame(self::HANDLE, $handle->current());
        $this->assertNull($handle->toWrite());
    }

    /**
     * A holder whose browser arrived with this handle.
     *
     * @param  ?string  $arrived  The handle; null for none.
     */
    private static function arrivedWith(?string $arrived): BrowserHandle
    {
        $handle = new BrowserHandle;
        $handle->arrived($arrived);

        return $handle;
    }
}
