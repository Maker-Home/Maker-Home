<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\OwnServiceHttp;
use App\Enums\Integrations\HttpMethod;
use App\Services\Integrations\CheckedOwnServiceHttp;
use App\Services\Integrations\PluginFolders;
use App\Support\Integrations\OwnServiceResponse;
use App\Support\Refusal;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Request as Psr7Request;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Hooks\FixedHostResolver;
use Tests\TestCase;

/**
 * Calls to a service of the system's own (docs/design.md SEC-65, OPS-6): only a host the environment names,
 * on its port, resolving to no global address, is called, pinned to the address checked; a name that
 * leads to the same place by another way is refused, a redirect is refused and never followed, and a
 * service named by mistake that resolves outside reaches nothing. Laravel's client is faked: nothing
 * leaves the process.
 */
final class CheckedOwnServiceHttpTest extends TestCase
{
    private FixedHostResolver $resolver;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->resolver = new FixedHostResolver([
            'mh-search' => ['192.0.2.1'],
            'mh-other' => ['192.0.2.1'],
            'sneaky.example.org' => ['192.0.2.1'],
            'outside' => ['93.184.215.14'],
            'mixed' => ['192.0.2.1', '93.184.215.14'],
        ]);
        Http::preventStrayRequests();
    }

    /**
     * The addresses a call may not reach, with the services named `mh-search:8108`, `mh-other`, `outside`,
     * `mixed` and `nowhere`.
     *
     * @return array<string, array{0: string}>
     */
    public static function refusedAddresses(): array
    {
        return [
            'a host the environment does not name' => ['http://elsewhere.example.org:8108/health'],
            'a name not on the list that resolves to the address of a service' => ['http://sneaky.example.org:8108/health'],
            'the address of a service, not its name' => ['http://192.0.2.1:8108/health'],
            'a named service on another port than the one named' => ['http://mh-search:9000/health'],
            'a named service on the default port when a port is named' => ['http://mh-search/health'],
            'a named service that resolves outside' => ['http://outside/health'],
            'a named service with one address outside' => ['http://mixed/health'],
            'a named service that does not resolve' => ['http://nowhere/health'],
            'a user and a password' => ['http://user:secret@mh-search:8108/health'],
            'another scheme' => ['ftp://mh-search:8108/health'],
            'no scheme' => ['mh-search:8108/health'],
            'loopback' => ['http://127.0.0.1:8108/health'],
        ];
    }

    #[DataProvider('refusedAddresses')]
    public function test_an_address_it_may_not_call_is_refused_and_not_called(string $address): void
    {
        Http::fake();
        $http = $this->http();

        $checked = $http->check($address);
        $sent = $http->send(HttpMethod::Get, $address);

        $this->assertInstanceOf(Refusal::class, $checked);
        $this->assertSame('addressRefused', $checked->code->value);
        $this->assertInstanceOf(Refusal::class, $sent);
        Http::assertNothingSent();
    }

    public function test_a_named_service_is_called_with_the_method_body_and_headers_as_given_and_its_answer_is_whole(): void
    {
        Http::fake(['http://mh-search:8108/*' => Http::response('{"ok":true}', 200)]);

        $answer = $this->http()->send(HttpMethod::Post, 'http://mh-search:8108/multi_search', ['Content-Type' => 'application/json', 'X-Key' => 'k'], '{"searches":[]}');
        $other = $this->http()->check('http://MH-OTHER/anything');

        $this->assertInstanceOf(OwnServiceResponse::class, $answer);
        $this->assertEquals(new OwnServiceResponse(200, null, '{"ok":true}'), $answer);
        $this->assertTrue($answer->succeeded());
        $this->assertTrue($other, 'A service named with no port is reached on any, and its name is matched without regard to case.');
        Http::assertSent(static fn (Request $request): bool => $request->url() === 'http://mh-search:8108/multi_search' && $request->method() === 'POST'
            && $request->body() === '{"searches":[]}' && $request->header('X-Key') === ['k']);
    }

    public function test_a_redirect_is_refused_and_not_followed(): void
    {
        Http::fake([
            'http://mh-search:8108/*' => Http::response('', 307, ['Location' => 'http://93.184.215.14/out']),
            'http://93.184.215.14/*' => Http::response('', 200),
        ]);

        $answer = $this->http()->send(HttpMethod::Get, 'http://mh-search:8108/collections');

        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame('addressRefused', $answer->code->value);
        Http::assertSentCount(1);
        Http::assertNotSent(static fn (Request $request): bool => str_starts_with($request->url(), 'http://93.184.215.14'));
    }

    public function test_no_answer_in_time_is_an_answer_of_its_own(): void
    {
        Http::fake(['http://mh-search:8108/*' => static fn (Request $request): RejectedPromise => new RejectedPromise(new ConnectException('Timed out', new Psr7Request('GET', $request->url())))]);

        $this->assertEquals(new OwnServiceResponse(null, 'noAnswer'), $this->http()->send(HttpMethod::Get, 'http://mh-search:8108/health'));
    }

    public function test_the_call_is_pinned_to_the_address_checked_follows_no_redirect_and_cuts_off_a_large_answer(): void
    {
        $tooLarge = new \ArrayObject;
        $options = $this->http()->options(['host' => 'mh-search', 'port' => 8108, 'address' => '192.0.2.1', 'scheme' => 'http'], 3, $tooLarge);

        $this->assertFalse($options['allow_redirects']);
        $this->assertTrue($options['verify']);
        $this->assertSame(['http'], $options['protocols']);
        $this->assertSame([3, 0.5], [$options['timeout'], $options['connect_timeout']], 'Connecting is held to well under a second, whatever the call may take.');
        $this->assertIsArray($options['curl']);
        $this->assertSame(['mh-search:8108:192.0.2.1'], $options['curl'][CURLOPT_RESOLVE]);
        $this->assertIsCallable($options['progress']);
        try {
            ($options['progress'])(0, OwnServiceHttp::MAX_ANSWER_BYTES + 1, 0, 0);
            $this->fail('An answer past the limit is cut off.');
        } catch (\RuntimeException) {
            $this->assertCount(1, $tooLarge);
        }
    }

    public function test_with_no_service_named_nothing_is_called(): void
    {
        $http = new CheckedOwnServiceHttp($this->app->make(Factory::class), $this->resolver, []);

        $this->assertInstanceOf(Refusal::class, $http->check('http://mh-search:8108/health'));
    }

    public function test_no_plugin_may_be_given_it_and_the_server_binds_the_checked_one(): void
    {
        $this->assertNotContains(OwnServiceHttp::class, PluginFolders::SERVICES, 'The search engine is the server\'s own, so no plugin is given the way to it.');
        $this->assertInstanceOf(CheckedOwnServiceHttp::class, $this->app->make(OwnServiceHttp::class));
    }

    /**
     * The calls, with the test's services named.
     */
    private function http(): CheckedOwnServiceHttp
    {
        return new CheckedOwnServiceHttp($this->app->make(Factory::class), $this->resolver, ['mh-search:8108', 'MH-Other', 'outside', 'mixed', 'nowhere', 'not a host!']);
    }
}
