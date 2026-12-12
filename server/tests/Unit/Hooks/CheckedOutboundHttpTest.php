<?php

declare(strict_types=1);

namespace Tests\Unit\Hooks;

use App\Contracts\SettingsReader;
use App\Services\Hooks\CheckedOutboundHttp;
use App\Support\Hooks\OutboundHttpSettings;
use App\Support\Hooks\OutboundResponse;
use App\Support\Refusal;
use App\Support\Settings\SettingChecks;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Request as Psr7Request;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Hooks\FixedHostResolver;
use Tests\Support\StaticSettings;
use Tests\TestCase;

/**
 * Calls out (docs/design.md SEC-65): an address is checked at every call, refused when it is not HTTPS or
 * resolves to anything not global unless its host is named as an exception, and the call is pinned to the
 * address checked, with the certificate verified, no redirect followed, and a time and a size limit.
 * Laravel's client is faked: nothing leaves the process.
 */
final class CheckedOutboundHttpTest extends TestCase
{
    private FixedHostResolver $resolver;

    private StaticSettings $settings;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->resolver = new FixedHostResolver([
            'listener.example.org' => ['93.184.215.14'],
            'inside.example.org' => ['192.0.2.1'],
            'local.example.org' => ['127.0.0.1'],
            'linklocal.example.org' => ['169.254.169.254'],
            'v6inside.example.org' => ['fd12:3456::1'],
            'mixed.example.org' => ['93.184.215.14', 'fe80::1'],
            'sitelocal.example.org' => ['fec0::5'],
        ]);
        $this->settings = new StaticSettings([
            OutboundHttpSettings::TIMEOUT_SECONDS => 7,
            OutboundHttpSettings::MAX_BYTES => 2048,
            OutboundHttpSettings::PRIVATE_HOSTS => [],
        ]);
        $this->swap(SettingsReader::class, $this->settings);
        Http::preventStrayRequests();
    }

    /**
     * The addresses a call may not reach.
     *
     * @return array<string, array{0: string}>
     */
    public static function refusedAddresses(): array
    {
        return [
            'plain http' => ['http://listener.example.org/hooks'],
            'no scheme' => ['listener.example.org/hooks'],
            'a user and password' => ['https://user:secret@listener.example.org/hooks'],
            'loopback in the address' => ['https://127.0.0.1/hooks'],
            'IPv6 loopback in the address' => ['https://[::1]/hooks'],
            'a private address in the address' => ['https://192.0.2.1/hooks'],
            'a name resolving to a private address' => ['https://inside.example.org/hooks'],
            'a name resolving to loopback' => ['https://local.example.org/hooks'],
            'a name resolving to link-local' => ['https://linklocal.example.org/hooks'],
            'a name resolving to a unique local IPv6 address' => ['https://v6inside.example.org/hooks'],
            'a name with one public and one link-local address' => ['https://mixed.example.org/hooks'],
            'a multicast address' => ['https://224.0.0.1/hooks'],
            'a name that does not resolve' => ['https://nowhere.example.org/hooks'],
            'a NAT64 address embedding a private address' => ['https://[64:ff9b::a00:1]/hooks'],
            'a local-use NAT64 address embedding a private address' => ['https://[64:ff9b:1::a00:1]/hooks'],
            'a local-use NAT64 address embedding a public address' => ['https://[64:ff9b:1::5db8:d70e]/hooks'],
            'a NAT64 address embedding loopback' => ['https://[64:ff9b::7f00:1]/hooks'],
            'a site-local IPv6 address' => ['https://[fec0::1]/hooks'],
            'a name resolving to a site-local IPv6 address' => ['https://sitelocal.example.org/hooks'],
        ];
    }

    #[DataProvider('refusedAddresses')]
    public function test_an_address_it_may_not_call_is_refused_and_not_called(string $address): void
    {
        Http::fake();
        $http = $this->http();

        $checked = $http->check($address);
        $posted = $http->post($address, '{}', ['Content-Type' => 'application/json']);

        $this->assertInstanceOf(Refusal::class, $checked);
        $this->assertSame('addressRefused', $checked->code->value);
        $this->assertInstanceOf(Refusal::class, $posted);
        Http::assertNothingSent();
    }

    public function test_a_public_address_is_called_with_the_body_and_headers_as_given(): void
    {
        Http::fake(['https://listener.example.org/*' => Http::response('', 202)]);

        $answer = $this->http()->post('https://listener.example.org/hooks', '{"id":"x"}', ['Content-Type' => 'application/json', 'MH-Signature' => 'abc']);

        $this->assertInstanceOf(OutboundResponse::class, $answer);
        $this->assertSame(202, $answer->status);
        $this->assertTrue($answer->succeeded());
        Http::assertSent(static fn (Request $request): bool => $request->url() === 'https://listener.example.org/hooks' && $request->method() === 'POST'
            && $request->body() === '{"id":"x"}' && $request->header('MH-Signature') === ['abc']);
    }

    public function test_the_time_limit_is_a_setting_from_one_to_thirty_seconds(): void
    {
        $checks = $this->app->make(SettingChecks::class);

        $this->assertSame([false, true, true, false], array_map(
            static fn (int $seconds): bool => $checks->problem(OutboundHttpSettings::TIMEOUT_SECONDS, $seconds) === null,
            [0, 1, OutboundHttpSettings::MOST_TIMEOUT_SECONDS, OutboundHttpSettings::MOST_TIMEOUT_SECONDS + 1],
        ));
    }

    public function test_a_nat64_address_embedding_a_public_address_may_be_called(): void
    {
        $this->assertTrue($this->http()->check('https://[64:ff9b::5db8:d70e]/hooks'), 'It reaches 93.184.215.14.');
        $this->assertTrue(CheckedOutboundHttp::isGlobal('2606:2800:21f:cb07:6820:80da:af6b:8b2c'));
    }

    public function test_a_host_named_as_an_exception_may_resolve_to_a_private_address(): void
    {
        $this->settings->set(OutboundHttpSettings::PRIVATE_HOSTS, ['inside.example.org']);

        $this->assertTrue($this->http()->check('https://inside.example.org/hooks'));
        $this->assertInstanceOf(Refusal::class, $this->http()->check('https://local.example.org/hooks'), 'Only the host named.');
        $this->assertInstanceOf(Refusal::class, $this->http()->check('https://192.0.2.1/hooks'), 'An address is never an exception by name.');
    }

    public function test_a_redirect_to_another_host_is_not_followed(): void
    {
        Http::fake([
            'https://listener.example.org/*' => Http::response('', 302, ['Location' => 'https://127.0.0.1/inside']),
            'https://127.0.0.1/*' => Http::response('', 200),
        ]);

        $answer = $this->http()->post('https://listener.example.org/hooks', '{}', ['Content-Type' => 'application/json']);

        $this->assertInstanceOf(OutboundResponse::class, $answer);
        $this->assertSame(302, $answer->status);
        $this->assertFalse($answer->succeeded(), 'A redirect is a failure, not a delivery.');
        Http::assertSentCount(1);
        Http::assertNotSent(static fn (Request $request): bool => str_starts_with($request->url(), 'https://127.0.0.1'));
    }

    public function test_the_call_is_pinned_to_the_address_checked_verifies_the_certificate_and_follows_no_redirect(): void
    {
        $tooLarge = new \ArrayObject;
        $options = $this->http()->options('listener.example.org', 443, '93.184.215.14', 7, 2048, $tooLarge);
        $v6 = $this->http()->options('other.example.org', 8443, '2606:2800:21f:cb07:6820:80da:af6b:8b2c', 7, 2048, $tooLarge);

        $this->assertTrue($options['verify']);
        $this->assertFalse($options['allow_redirects']);
        $this->assertSame([7, 7], [$options['timeout'], $options['connect_timeout']]);
        $this->assertIsArray($options['curl']);
        $this->assertSame(['listener.example.org:443:93.184.215.14'], $options['curl'][CURLOPT_RESOLVE]);
        $this->assertSame(['https'], $options['protocols']);
        $this->assertIsArray($v6['curl']);
        $this->assertSame(['other.example.org:8443:[2606:2800:21f:cb07:6820:80da:af6b:8b2c]'], $v6['curl'][CURLOPT_RESOLVE]);
    }

    public function test_an_answer_past_the_size_limit_is_cut_off(): void
    {
        $tooLarge = new \ArrayObject;
        $options = $this->http()->options('listener.example.org', 443, '93.184.215.14', 7, 2048, $tooLarge);
        $this->assertIsCallable($options['progress']);

        ($options['progress'])(0, 1024, 0, 0);
        $this->assertCount(0, $tooLarge);
        try {
            ($options['progress'])(0, 4096, 0, 0);
            $this->fail('An answer past the limit is cut off.');
        } catch (\RuntimeException) {
            $this->assertCount(1, $tooLarge);
        }
    }

    public function test_a_body_past_the_size_limit_is_not_sent_and_no_answer_in_time_is_a_failure(): void
    {
        Http::fake(['https://listener.example.org/*' => static fn (Request $request): RejectedPromise => new RejectedPromise(new ConnectException('Timed out', new Psr7Request('POST', $request->url())))]);

        $large = $this->http()->post('https://listener.example.org/hooks', str_repeat('x', 4096), []);
        $late = $this->http()->post('https://listener.example.org/hooks', '{}', []);

        $this->assertEquals(new OutboundResponse(null, 'bodyTooLarge'), $large);
        $this->assertEquals(new OutboundResponse(null, 'noAnswer'), $late);
        Http::assertSentCount(1);
    }

    /**
     * The call out under test, over the faked client.
     */
    private function http(): CheckedOutboundHttp
    {
        return new CheckedOutboundHttp($this->app->make(Factory::class), $this->resolver, $this->settings);
    }
}
