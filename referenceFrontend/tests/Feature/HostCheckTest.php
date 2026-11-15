<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\EnvironmentName;
use App\Http\Middleware\CheckHost;
use App\Support\FrontendWiring;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * In production the frontend answers only the names it is served on, the hosts of MH_FRONTEND_ADDRESSES,
 * so no page, link, form or redirect is ever drawn for a Host a sender made up; any other is not found,
 * before anything reads the request. A developer's machine and a test run answer any name (docs/design.md
 * D202).
 */
final class HostCheckTest extends TestCase
{
    public function test_in_production_a_host_that_is_not_one_of_the_frontends_own_is_not_found_and_named_nowhere(): void
    {
        Http::fake();
        $this->inProduction('https://members.example.org,https://door.example.org:8443');

        foreach (['GET', 'POST'] as $method) {
            $answer = $this->call($method, 'https://forged.example.net/signIn');

            $answer->assertNotFound();
            $this->assertStringNotContainsString('forged.example.net', (string) $answer->getContent(), $method);
            $this->assertNull($answer->headers->get('Location'), $method);
            $this->assertSame([], $answer->headers->getCookies(), 'No session is opened for it.');
            $this->assertStringContainsString('no-store', (string) $answer->headers->get('Cache-Control'));
        }
        $this->call('GET', 'https://members.example.org.forged.example.net/')->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_in_production_each_of_the_frontends_own_names_is_answered_whatever_its_case_or_port(): void
    {
        Http::fake();
        $this->inProduction('https://members.example.org,https://door.example.org:8443');

        foreach (['https://members.example.org/', 'https://MEMBERS.Example.org/', 'https://door.example.org:8443/', 'https://door.example.org/'] as $address) {
            $answer = $this->get($address);

            $answer->assertOk();
            $answer->assertSee('href="'.strtolower(rtrim($address, '/')).'/signIn"', false);
        }
    }

    public function test_a_developers_machine_and_a_test_run_answer_any_name(): void
    {
        Http::fake();
        foreach ([EnvironmentName::Local, EnvironmentName::Testing] as $environment) {
            $this->app->instance(EnvironmentName::class, $environment);

            $this->get('http://anything.localhost:8191/')->assertOk();
        }
    }

    public function test_the_check_is_the_first_step_of_every_request(): void
    {
        $this->assertSame(CheckHost::class, $this->app->make(Kernel::class)->getGlobalMiddleware()[0] ?? null);
        $this->inProduction('https://members.example.org');
        $reached = false;

        $answer = $this->app->make(CheckHost::class)->handle(Request::create('https://elsewhere.example.org/'), static function () use (&$reached): Response {
            $reached = true;

            return new Response('');
        });

        $this->assertSame(404, $answer->getStatusCode());
        $this->assertFalse($reached, 'Nothing after it reads the request.');
    }

    /**
     * Run as production does, with the frontend served on these addresses.
     *
     * @param  string  $addresses  MH_FRONTEND_ADDRESSES.
     */
    private function inProduction(string $addresses): void
    {
        $this->app->instance(EnvironmentName::class, EnvironmentName::Production);
        $this->app->instance(FrontendWiring::class, FrontendWiring::fromConfiguration([...config('frontend'), 'frontend_addresses' => $addresses]));
    }
}
