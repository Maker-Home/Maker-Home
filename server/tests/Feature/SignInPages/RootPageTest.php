<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FirstParty\MarkedFrontends;
use Tests\Support\FirstParty\OnlyFrontends;

/**
 * The server's root, `/` (docs/design.md API-13): a browser is sent with a 303 to the first-party
 * frontend's home, the earliest registered of two, with nothing kept between and no cookie set; while no
 * frontend is registered it is not found, as the pages' own page.
 */
final class RootPageTest extends SignInPagesTestCase
{
    public function test_the_root_sends_a_browser_to_the_earliest_frontends_home_and_keeps_nothing(): void
    {
        $earliest = null;

        $response = $this->among(function () use (&$earliest): void {
            $earliest = $this->app->make(MarkedFrontends::class)->make()->origin;
            $this->travel(5)->seconds();
            $this->app->make(MarkedFrontends::class)->make();
        });

        $response->assertStatus(303);
        $this->assertSame($earliest.'/', $response->headers->get('Location'));
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame([], $response->headers->getCookies(), 'No session is opened and no cookie is set.');
    }

    public function test_the_root_is_not_found_while_no_frontend_is_registered(): void
    {
        $response = $this->among(static function (): void {});

        $response->assertStatus(404);
        $this->assertStringContainsString('There is no page at this address.', (string) $response->getContent());
        $this->assertSame([], $response->headers->getCookies());
    }

    /**
     * The answer to a browser's `GET /` among the frontends a test registers, and none other.
     *
     * @param  \Closure(): void  $frontends  Registers them.
     * @return TestResponse<Response>
     */
    private function among(\Closure $frontends): TestResponse
    {
        return $this->app->make(OnlyFrontends::class)->among($frontends, fn (): TestResponse => $this->browse('GET', '/'));
    }
}
