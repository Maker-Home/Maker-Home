<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Support\Api\PlainHttp;
use App\Support\Api\StandardRefusals;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Hardware\PlainHttpSetting;

/**
 * Over plain HTTP the server takes three calls and nothing else, every other route refused `httpsRequired`
 * (SEC-68).
 */
#[Group('rules')]
final class PlainHttpRuleTest extends HardwareTestCase
{
    public function test_every_operation_and_sign_in_page_is_refused_over_plain_http_but_the_three(): void
    {
        $legacy = $this->legacyReader($this->manager()['headers']);
        PlainHttpSetting::set(true);
        $taken = [];
        $refused = 0;
        $words = StandardRefusals::httpsRequired()->devMessage;

        foreach ($this->app->make('router')->getRoutes()->getRoutes() as $route) {
            /** @var Route $route */
            $method = array_values(array_diff($route->methods(), ['HEAD']))[0] ?? 'GET';
            $path = '/'.preg_replace('/\{(\w+)\??\}/', 'sample', $route->uri());
            $request = Request::create('http://localhost'.$path, $method, [], [], [], [
                'REMOTE_ADDR' => $this->address,
                'MH_LISTENER' => 'legacyHardware',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_MH_INTEGRATION_KEY' => $legacy['key'],
            ]);
            $response = $this->app->make(HttpKernel::class)->handle($request);
            $body = json_decode((string) $response->getContent(), true);
            // The two OAuth addresses answer every refusal in OAuth's own terms, with the developer's words.
            $said = is_array($body) && is_array($body['error'] ?? null) ? $body['error']['devMessage'] ?? null : (is_array($body) ? $body['error_description'] ?? null : null);
            if ($response->getStatusCode() === 403 && $said === $words) {
                $refused++;
            } else {
                $taken[] = [$method, $path];
            }
        }

        sort($taken);
        $expected = PlainHttp::CALLS;
        sort($expected);
        $this->assertSame($expected, $taken, 'Only the three are taken.');
        $this->assertGreaterThan(100, $refused, 'Every other operation and page was sent.');
    }
}
