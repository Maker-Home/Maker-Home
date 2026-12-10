<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\SignIn\ClientService;
use App\Services\SignInPages\LinkLandings;
use App\Support\SignInPages\SignInPagesNotices;
use Illuminate\Support\Str;
use Tests\Support\FirstParty\MarkedFrontend;
use Tests\Support\FirstParty\MarkedFrontends;
use Tests\Support\FirstParty\OnlyFrontends;

/**
 * Where a link of the sign-in pages lands (docs/design.md API-13, SEC-20): where it was asked from, first,
 * while that is still a live first-party frontend, as a job sent later asks again: the frontend whose
 * marked key made the call, or the one that sent the browser to the server's pages, at the origin of the
 * return address the browser came with; else on the first-party frontend on file, the earliest registered
 * client a live marked key names; else nowhere but the server's own page. A frontend whose key was
 * revoked, or whose client was removed, is not on file. Every landing is the frontend's one path for
 * links.
 */
final class LinkLandingsTest extends SignInPagesTestCase
{
    public function test_a_stated_origin_of_a_live_frontend_comes_first(): void
    {
        $stated = null;

        $landing = $this->among(function () use (&$stated): void {
            $this->frontend();
            $this->travel(5)->seconds();
            $stated = $this->frontend()->origin;
        }, function () use (&$stated): ?string {
            return $this->landings()->landing($stated);
        });

        $this->assertSame($stated.'/signIn/link', $landing);
    }

    public function test_a_stated_origin_no_longer_of_a_live_frontend_falls_back_to_the_frontend_on_file(): void
    {
        $onFile = null;
        $revoked = null;
        $removed = null;

        $landings = $this->among(function () use (&$onFile, &$revoked, &$removed): void {
            $onFile = $this->frontend()->origin;
            $this->travel(5)->seconds();
            $gone = $this->frontend();
            $this->app->make(IntegrationKeyService::class)->revoke($gone->key);
            $revoked = $gone->origin;
            $other = $this->frontend();
            $this->app->make(ClientService::class)->remove($other->client);
            $removed = $other->origin;
        }, fn (): array => [
            $this->landings()->landing((string) $revoked),
            $this->landings()->landing((string) $removed),
            $this->landings()->landing('https://never-registered.example.org'),
            $this->landings()->landing('not an origin'),
        ]);

        $this->assertSame(array_fill(0, 4, $onFile.'/signIn/link'), $landings);
    }

    public function test_with_none_stated_the_earliest_frontend_on_file_is_the_landing(): void
    {
        $earliest = null;

        $landing = $this->among(function () use (&$earliest): void {
            $earliest = $this->frontend()->origin;
            $this->travel(5)->seconds();
            $this->frontend();
        }, fn (): ?string => $this->landings()->landing(null));

        $this->assertSame($earliest.'/signIn/link', $landing);
    }

    public function test_with_none_stated_and_none_on_file_the_landing_is_the_servers_own(): void
    {
        $this->assertNull($this->among(static function (): void {}, fn (): ?string => $this->landings()->landing(null)));
    }

    public function test_a_frontend_whose_key_was_revoked_or_whose_client_was_removed_is_not_on_file(): void
    {
        $live = null;

        $landing = $this->among(function () use (&$live): void {
            $this->app->make(IntegrationKeyService::class)->revoke($this->frontend()->key);
            $this->travel(5)->seconds();
            $this->app->make(ClientService::class)->remove($this->frontend()->client);
            $this->travel(5)->seconds();
            $live = $this->frontend()->origin;
        }, fn (): ?string => $this->landings()->landing(null));

        $this->assertSame($live.'/signIn/link', $landing);
    }

    public function test_a_reset_asked_on_the_pages_lands_on_the_return_address_the_browser_came_through(): void
    {
        $address = $this->addressOf($this->people->withSignIn());
        $through = null;

        $link = $this->among(function () use (&$through): void {
            $frontend = $this->frontend(2);
            $through = $frontend->client->redirect_uris[1];
            $this->arriveFrom($frontend, $through);
        }, fn (): string => $this->resetOnThePages($address));

        $this->assertLandsOn('https://'.parse_url((string) $through, PHP_URL_HOST), $link);
    }

    public function test_a_sign_in_link_asked_on_the_pages_lands_on_the_app_that_sent_the_browser_not_the_one_on_file(): void
    {
        $address = $this->addressOf($this->people->withSignIn());
        $second = null;

        $link = $this->among(function () use (&$second): void {
            $this->frontend();
            $this->travel(5)->seconds();
            $second = $this->frontend();
            $this->arriveFrom($second, $second->client->redirect_uris[0]);
        }, function () use ($address): string {
            $this->browse('POST', '/signIn/link', ['address' => $address]);
            $this->workQueue();

            return $this->sentLink(SignInPagesNotices::SIGN_IN_LINK, $address);
        });

        $this->assertNotNull($second);
        $this->assertLandsOn($second->origin, $link);
    }

    public function test_a_reset_asked_on_the_pages_from_an_app_whose_key_was_revoked_or_client_removed_lands_on_the_frontend_on_file(): void
    {
        foreach (['revoked', 'removed'] as $how) {
            $this->cookie = null;
            $address = $this->addressOf($this->people->withSignIn());
            $onFile = null;

            $link = $this->among(function () use (&$onFile, $how, $address): void {
                $onFile = $this->frontend()->origin;
                $this->travel(5)->seconds();
                $gone = $this->frontend();
                $this->arriveFrom($gone, $gone->client->redirect_uris[0]);
                $this->browse('POST', '/signIn/reset', ['address' => $address]);
                if ($how === 'revoked') {
                    $this->app->make(IntegrationKeyService::class)->revoke($gone->key);
                } else {
                    $this->app->make(ClientService::class)->remove($gone->client);
                }
            }, function () use ($address): string {
                $this->workQueue();

                return $this->sentLink(SignInPagesNotices::RESET_LINK, $address);
            });

            $this->assertLandsOn($onFile, $link);
        }
    }

    public function test_a_reset_asked_on_the_pages_with_no_app_behind_it_lands_on_the_frontend_on_file(): void
    {
        $address = $this->addressOf($this->people->withSignIn());
        $onFile = null;

        $link = $this->among(function () use (&$onFile): void {
            $onFile = $this->frontend()->origin;
        }, fn (): string => $this->resetOnThePages($address));

        $this->assertLandsOn($onFile, $link);
    }

    public function test_a_reset_asked_on_the_pages_with_no_frontend_registered_lands_on_the_servers_page(): void
    {
        $address = $this->addressOf($this->people->withSignIn());

        $link = $this->among(static function (): void {}, fn (): string => $this->resetOnThePages($address));

        $this->assertLandsOn(null, $link);
    }

    /**
     * Do something among the frontends a test registers, and none other.
     *
     * @template T
     *
     * @param  \Closure(): void  $frontends  Registers them.
     * @param  \Closure(): T  $then  What is done.
     * @return T
     */
    private function among(\Closure $frontends, \Closure $then): mixed
    {
        return $this->app->make(OnlyFrontends::class)->among($frontends, $then);
    }

    /**
     * A first-party frontend registered now.
     *
     * @param  int  $origins  How many return addresses its client registers, each on an origin of its own.
     */
    private function frontend(int $origins = 1): MarkedFrontend
    {
        return $this->app->make(MarkedFrontends::class)->make($origins);
    }

    /**
     * The browser arrives at the sign-in pages as a client sends it, from the authorization address with
     * one of the client's return addresses.
     *
     * @param  MarkedFrontend  $frontend  The client's frontend.
     * @param  string  $returnAddress  The return address it gives.
     */
    private function arriveFrom(MarkedFrontend $frontend, string $returnAddress): void
    {
        $sent = $this->browse('GET', '/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $frontend->client->public_id,
            'redirect_uri' => $returnAddress,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', Str::random(64), true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'state' => 'state-'.Str::random(16),
            'scope' => 'everything',
        ]));
        $this->assertSame('/signIn', $this->pathOf($sent), 'The browser is sent to sign in.');
    }

    /**
     * Ask for a reset link on the server's page, let the worker send it, and take its full address.
     *
     * @param  string  $address  The address typed.
     */
    private function resetOnThePages(string $address): string
    {
        $this->browse('POST', '/signIn/reset', ['address' => $address]);
        $this->workQueue();

        return $this->sentLink(SignInPagesNotices::RESET_LINK, $address);
    }

    /**
     * The landings.
     */
    private function landings(): LinkLandings
    {
        return $this->app->make(LinkLandings::class);
    }
}
