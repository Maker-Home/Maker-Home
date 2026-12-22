<?php

declare(strict_types=1);

namespace Tests\Unit\Hooks;

use App\Services\Hooks\CheckedBuildingHttp;
use App\Support\Hooks\OutboundHttpSettings;
use App\Support\Hooks\OutboundResponse;
use App\Support\IntegrationKeys\IntegrationKeySettings;
use App\Support\Refusal;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\StaticSettings;
use Tests\TestCase;

/**
 * The one call into the building, a hook to a piece of hardware (docs/design.md SEC-65, HW-7): plain HTTP to
 * an IP address inside the setting `buildingNetworkRanges`, at a port from 1024 and the path `/hook` or `/setUp`, and
 * nowhere else; checked at every call, with no redirect followed. Laravel's client is faked: nothing leaves
 * the process.
 */
final class CheckedBuildingHttpTest extends TestCase
{
    private StaticSettings $settings;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings = new StaticSettings([
            OutboundHttpSettings::MAX_BYTES => 2048,
            IntegrationKeySettings::BUILDING_NETWORK_RANGES => ['198.51.100.0/24', 'fd00:1::/64', '127.0.0.0/8', '169.254.0.0/16', '224.0.0.0/4'],
        ]);
        Http::preventStrayRequests();
    }

    /**
     * The addresses no hook may reach, even inside the building's ranges.
     *
     * @return array<string, array{0: string}>
     */
    public static function refusedUrls(): array
    {
        return [
            'https' => ['https://198.51.100.5:8437/hook'],
            'a host name' => ['http://reader.example.org:8437/hook'],
            'outside the ranges' => ['http://203.0.113.5:8437/hook'],
            'loopback, though listed' => ['http://127.0.0.1:8437/hook'],
            'link-local, though listed' => ['http://169.254.10.10:8437/hook'],
            'multicast, though listed' => ['http://224.0.0.5:8437/hook'],
            'unspecified' => ['http://0.0.0.0:8437/hook'],
            'a low port' => ['http://198.51.100.5:80/hook'],
            'no port' => ['http://198.51.100.5/hook'],
            'another path' => ['http://198.51.100.5:8437/other'],
            'the set-up path at another port' => ['http://198.51.100.5:9000/setUp'],
            'a query' => ['http://198.51.100.5:8437/hook?x=1'],
            'a fragment' => ['http://198.51.100.5:8437/hook#x'],
            'a user' => ['http://user@198.51.100.5:8437/hook'],
        ];
    }

    #[DataProvider('refusedUrls')]
    public function test_an_address_is_refused_unless_it_is_a_piece_inside_the_building(string $url): void
    {
        $http = new CheckedBuildingHttp($this->app->make(Factory::class), $this->settings);

        $checked = $http->check($url);
        $posted = $http->post($url, '{}', []);

        $this->assertInstanceOf(Refusal::class, $checked);
        $this->assertSame('addressRefused', $checked->code->value);
        $this->assertInstanceOf(Refusal::class, $posted);
    }

    public function test_a_piece_inside_the_building_is_called_by_plain_http_with_no_redirect_followed(): void
    {
        Http::fake(['http://198.51.100.5:8437/hook' => Http::response('', 204), 'http://[fd00:1::5]:8437/hook' => Http::response('', 302, ['Location' => 'https://elsewhere.example.org/'])]);
        $http = new CheckedBuildingHttp($this->app->make(Factory::class), $this->settings);

        $this->assertTrue($http->check(CheckedBuildingHttp::urlOf('198.51.100.5', 8437)));
        $this->assertEquals(new OutboundResponse(204, null), $http->post('http://198.51.100.5:8437/hook', '{}', ['Content-Type' => 'application/json']));
        $this->assertSame(302, ($response = $http->post(CheckedBuildingHttp::urlOf('fd00:1::5', 8437), '{}', [])) instanceof OutboundResponse ? $response->status : null, 'A redirect is answered as it is, never followed.');
        Http::assertSentCount(2);
        Http::assertSent(static fn (Request $request): bool => $request->url() === 'http://198.51.100.5:8437/hook' && $request->body() === '{}');
    }

    public function test_a_key_is_sent_to_a_pieces_set_up_address_and_its_answer_read(): void
    {
        Http::fake(['http://198.51.100.7:8437/setUp' => Http::response('', 422)]);
        $http = new CheckedBuildingHttp($this->app->make(Factory::class), $this->settings);
        $url = CheckedBuildingHttp::setUpUrlOf('198.51.100.7');

        $this->assertTrue($http->check($url));
        $this->assertEquals(new OutboundResponse(422, null), $http->post($url, '{"key":"x"}', ['Content-Type' => 'application/json'], CheckedBuildingHttp::SET_UP_SECONDS));
        Http::assertSent(static fn (Request $request): bool => $request->url() === 'http://198.51.100.7:8437/setUp' && $request->method() === 'POST' && $request->body() === '{"key":"x"}');
    }

    public function test_a_piece_is_asked_at_its_set_up_address_by_get_and_a_refused_address_is_not_asked(): void
    {
        Http::fake(['http://198.51.100.7:8437/setUp' => Http::response('', 403)]);
        $http = new CheckedBuildingHttp($this->app->make(Factory::class), $this->settings);

        $this->assertEquals(new OutboundResponse(403, null), $http->get(CheckedBuildingHttp::setUpUrlOf('198.51.100.7'), CheckedBuildingHttp::PROBE_SECONDS));
        $this->assertInstanceOf(Refusal::class, $http->get(CheckedBuildingHttp::setUpUrlOf('203.0.113.7'), CheckedBuildingHttp::PROBE_SECONDS));
        Http::assertSentCount(1);
        Http::assertSent(static fn (Request $request): bool => $request->url() === 'http://198.51.100.7:8437/setUp' && $request->method() === 'GET' && $request->body() === '');
    }

    public function test_an_empty_building_network_refuses_every_address(): void
    {
        $this->settings->set(IntegrationKeySettings::BUILDING_NETWORK_RANGES, []);
        $http = new CheckedBuildingHttp($this->app->make(Factory::class), $this->settings);

        $this->assertInstanceOf(Refusal::class, $http->check('http://198.51.100.5:8437/hook'));
    }
}
