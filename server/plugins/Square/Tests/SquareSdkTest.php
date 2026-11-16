<?php

declare(strict_types=1);

namespace Plugins\Square\Tests;

use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\PluginNonsense;
use App\Contracts\Capabilities\PluginSettings;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use PHPUnit\Framework\TestCase;
use Plugins\Square\SquareSdk;
use Plugins\Square\SquareSettings;
use Square\Exceptions\SquareApiException;
use Square\Locations\Requests\GetLocationsRequest;
use Square\Payments\Requests\CreatePaymentRequest;
use Square\SquareClient;
use Square\Types\CreatePaymentResponse;
use Square\Types\GetLocationResponse;
use Square\Types\Money;

/**
 * Square's SDK as the plugin makes it (docs/design.md D291): at the address the sandbox setting chooses,
 * under the settings' token and the SDK's API version, through Laravel's client with the care every call
 * out takes, retried once with a bounded wait, and what it throws turned into the plugin's own answers
 * with nothing of the body in them.
 */
final class SquareSdkTest extends TestCase
{
    /** A body the answers carry that no message may hold. */
    private const string SECRET_DETAIL = 'DetailOfTheAnswerNeverRepeated';

    /** @var list<array{0: Request, 1: array<string, mixed>}> Each request sent, with the options it was sent under. */
    private array $sent = [];

    /** @var list<int> The waits asked for between two tries, in microseconds. */
    private array $waits = [];

    /**
     * Every request goes to production's address or the sandbox's, under the token and the sdk s version.
     */
    public function test_every_request_goes_to_production_s_address_or_the_sandbox_s_under_the_token_and_the_sdk_s_version(): void
    {
        $sdk = $this->sdk(static fn (): PromiseInterface => Factory::response((string) json_encode(['location' => ['id' => RecordedSquare::LOCATION]])));

        $live = $sdk->call(self::settings(false), 'locations', false, self::readLocation());
        $sandbox = $sdk->call(self::settings(true), 'locations', false, self::readLocation());

        $this->assertInstanceOf(GetLocationResponse::class, $live);
        $this->assertInstanceOf(GetLocationResponse::class, $sandbox);
        $this->assertSame(['https://connect.squareup.com/v2/locations/'.RecordedSquare::LOCATION, 'https://connect.squareupsandbox.com/v2/locations/'.RecordedSquare::LOCATION], array_map(static fn (array $pair): string => $pair[0]->url(), $this->sent));
        foreach ($this->sent as [$request]) {
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer '.RecordedSquare::TOKEN));
            $this->assertSame([SquareSdk::apiVersion()], $request->header('Square-Version'));
        }
    }

    /**
     * Every request verifies the certificate follows no redirect takes https alone and has a timeout and a size limit.
     */
    public function test_every_request_verifies_the_certificate_follows_no_redirect_takes_https_alone_and_has_a_timeout_and_a_size_limit(): void
    {
        $sdk = $this->sdk(static fn (): PromiseInterface => Factory::response('{}'));

        $sdk->call(self::settings(false), 'locations', false, self::readLocation());

        $options = $this->sent[0][1];
        $this->assertSame([true, false, ['https'], SquareSdk::TIMEOUT_SECONDS, SquareSdk::TIMEOUT_SECONDS], [$options['verify'] ?? null, $options['allow_redirects'] ?? null, $options['protocols'] ?? null, $options['timeout'] ?? null, $options['connect_timeout'] ?? null]);
        $this->assertIsCallable($options['on_headers'] ?? null, 'The size of an answer is checked as its headers arrive.');
        $this->assertIsCallable($options['progress'] ?? null, 'And as its body arrives.');
    }

    /**
     * A redirect is not followed and is refused for a read and thrown for a call that acts.
     */
    public function test_a_redirect_is_not_followed_and_is_refused_for_a_read_and_thrown_for_a_call_that_acts(): void
    {
        $sdk = $this->sdk(static fn (): PromiseInterface => Factory::response('{"location": {"id": "elsewhere"}}', 302, ['Location' => 'https://elsewhere.example.org/']));

        $read = $sdk->call(self::settings(false), 'locations', false, self::readLocation());
        try {
            $sdk->call(self::settings(false), 'payments', true, self::pay());
            $this->fail('A redirect of a call that acts is thrown.');
        } catch (PluginFailure $failure) {
            $this->assertStringContainsString('redirect', $failure->getMessage());
        }

        $this->assertInstanceOf(Refusal::class, $read);
        $this->assertSame(RefusalCode::Unavailable, $read->code);
        foreach ($this->sent as [$request]) {
            $this->assertStringStartsWith('https://connect.squareup.com/', $request->url(), 'Only Square\'s own address is asked, never the one it points to.');
        }
    }

    /**
     * An answer past the size limit is a failure.
     */
    public function test_an_answer_past_the_size_limit_is_a_failure(): void
    {
        $sdk = $this->sdk(static fn (): PromiseInterface => Factory::response((string) json_encode(['location' => ['id' => 'L1', 'description' => str_repeat('x', SquareSdk::MAXIMUM_BYTES)]])));

        $this->expectException(PluginFailure::class);
        $this->expectExceptionMessage('larger than the plugin takes');

        $sdk->call(self::settings(false), 'locations', false, self::readLocation());
    }

    /**
     * A request with no answer is retried once and then is a timeout.
     */
    public function test_a_request_with_no_answer_is_retried_once_and_then_is_a_timeout(): void
    {
        $tries = 0;
        $sdk = $this->sdk(static function (Request $request) use (&$tries): PromiseInterface {
            $tries++;

            return $tries <= 2 ? Factory::failedConnection()($request) : Factory::response((string) json_encode(['location' => ['id' => RecordedSquare::LOCATION]]));
        });

        try {
            $sdk->call(self::settings(false), 'payments', true, self::pay());
            $this->fail('A call with no answer on either try is a timeout.');
        } catch (PluginTimedOut) {
        }
        $answered = $sdk->call(self::settings(false), 'locations', false, self::readLocation());
        $tried = count($this->sent);

        $this->assertSame(1 + SquareSdk::RETRIES + 1, $tried, 'The call that got no answer was tried and retried, and the next answered at once.');
        $this->assertInstanceOf(GetLocationResponse::class, $answered);
        $this->assertSame((string) $this->sent[0][0]->body(), (string) $this->sent[1][0]->body(), 'The retry sends the same body, and so the same idempotency key.');
    }

    /**
     * Square s own failure is retried once with a wait no longer than the bound however long square asks.
     */
    public function test_square_s_own_failure_is_retried_once_with_a_wait_no_longer_than_the_bound_however_long_square_asks(): void
    {
        $sdk = $this->sdk(static fn (): PromiseInterface => Factory::response((string) json_encode(['errors' => [['category' => 'RATE_LIMIT_ERROR', 'code' => 'RATE_LIMITED', 'detail' => self::SECRET_DETAIL]]]), 429, ['Retry-After' => '60']));

        $limited = $sdk->call(self::settings(false), 'payments', true, self::pay());
        $this->assertCount(2, $this->sent, 'Over the limit, a request is retried once.');
        $this->assertCount(1, $this->waits);
        $this->assertLessThanOrEqual(SquareSdk::MAX_RETRY_WAIT_MICROSECONDS, $this->waits[0], 'Square asked a minute; the wait is held to its bound, so both tries end inside the limit on one plugin call.');

        $this->sent = [];
        $failing = $this->sdk(static fn (): PromiseInterface => Factory::response((string) json_encode(['errors' => [['category' => 'API_ERROR', 'code' => 'INTERNAL_SERVER_ERROR', 'detail' => self::SECRET_DETAIL]]]), 500));
        $read = $failing->call(self::settings(false), 'locations', false, self::readLocation());
        try {
            $failing->call(self::settings(false), 'payments', true, self::pay());
            $this->fail('Square\'s own failure of a call that acts is thrown.');
        } catch (PluginFailure $failure) {
            $this->assertStringNotContainsString(self::SECRET_DETAIL, $failure->getMessage(), 'Nothing of the body is carried.');
        }

        $this->assertInstanceOf(Refusal::class, $limited);
        $this->assertStringContainsString('rate limit', $limited->message);
        $this->assertInstanceOf(Refusal::class, $read);
        $this->assertCount(4, $this->sent, 'Each call was retried once.');
        $this->assertStringNotContainsString(self::SECRET_DETAIL, $limited->message.$limited->devMessage.$read->message.$read->devMessage);
    }

    /**
     * A refusal of square s is handed back to be read and an answer not of its form is refused or thrown.
     */
    public function test_a_refusal_of_square_s_is_handed_back_to_be_read_and_an_answer_not_of_its_form_is_refused_or_thrown(): void
    {
        $refusing = $this->sdk(static fn (): PromiseInterface => Factory::response((string) json_encode(['errors' => [['category' => 'INVALID_REQUEST_ERROR', 'code' => 'NOT_FOUND', 'field' => 'location_id']]]), 404));
        $notFound = $refusing->call(self::settings(false), 'locations', false, self::readLocation());

        $mistyped = $this->sdk(static fn (): PromiseInterface => Factory::response((string) json_encode(['payment' => ['id' => 'P1', 'amount_money' => 'not an amount']])));
        $read = $mistyped->call(self::settings(false), 'payments', false, self::pay());
        try {
            $mistyped->call(self::settings(false), 'payments', true, self::pay());
            $this->fail('An answer to a call that acts not of the form Square documents is thrown.');
        } catch (PluginNonsense) {
        }

        $this->assertInstanceOf(SquareApiException::class, $notFound);
        $this->assertSame(404, $notFound->getStatusCode());
        $this->assertInstanceOf(Refusal::class, $read);
    }

    /**
     * The sdk is made with settings that can call and no others.
     */
    public function test_the_sdk_is_made_with_settings_that_can_call_and_no_others(): void
    {
        $this->expectException(\LogicException::class);

        $this->sdk(static fn (): PromiseInterface => Factory::response('{}'))->client(SquareSettings::read(new PluginSettings([])));
    }

    /**
     * The SDK over a faked client, every request kept with its options and every wait kept, none waited.
     *
     * @param  \Closure(Request): PromiseInterface  $answer  Answers each request.
     */
    private function sdk(\Closure $answer): SquareSdk
    {
        $http = new Factory;
        $http->fake(function (Request $request, array $options) use ($answer): PromiseInterface {
            $this->sent[] = [$request, $options];

            return $answer($request);
        });

        return new SquareSdk($http, null, function (int $microseconds): void {
            $this->waits[] = $microseconds;
        });
    }

    /**
     * Settings that can call, of the real account or of the sandbox.
     *
     * @param  bool  $sandbox  Whether of the sandbox.
     */
    private static function settings(bool $sandbox): SquareSettings
    {
        return SquareSettings::read(new PluginSettings([
            'accessToken' => RecordedSquare::TOKEN,
            'applicationId' => ($sandbox ? 'sandbox-sq0idb-' : 'sq0idp-').'RecordedApplication01',
            'locationId' => RecordedSquare::LOCATION,
            'sandbox' => $sandbox,
        ]));
    }

    /**
     * A read of the location.
     *
     * @return \Closure(SquareClient): GetLocationResponse
     */
    private static function readLocation(): \Closure
    {
        return static fn (SquareClient $square): GetLocationResponse => $square->locations->get(new GetLocationsRequest(['locationId' => RecordedSquare::LOCATION]));
    }

    /**
     * A payment, which acts.
     *
     * @return \Closure(SquareClient): CreatePaymentResponse
     */
    private static function pay(): \Closure
    {
        return static fn (SquareClient $square): CreatePaymentResponse => $square->payments->create(new CreatePaymentRequest([
            'idempotencyKey' => 'key-of-the-test-payment',
            'sourceId' => 'cnon:ok-sdk',
            'amountMoney' => new Money(['amount' => 100, 'currency' => 'USD']),
            'locationId' => RecordedSquare::LOCATION,
        ]));
    }
}
