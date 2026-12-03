<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\SignIn\ClientService;
use App\Services\SignInPages\LinkLandings;
use Tests\Support\FirstParty\MarkedFrontend;
use Tests\Support\FirstParty\MarkedFrontends;
use Tests\Support\FirstParty\OnlyFrontends;

/**
 * Where a link of the sign-in pages lands (docs/design.md API-13, SEC-20): on the frontend whose marked
 * key made the call that caused it, first, while that is still a live first-party frontend, as a job sent
 * later asks again; else on the first-party frontend on file, the earliest
 * registered client a live marked key names; else nowhere but the server's own page. A frontend whose key
 * was revoked, or whose client was removed, is not on file. Every landing is the frontend's one path for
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
     */
    private function frontend(): MarkedFrontend
    {
        return $this->app->make(MarkedFrontends::class)->make();
    }

    /**
     * The landings.
     */
    private function landings(): LinkLandings
    {
        return $this->app->make(LinkLandings::class);
    }
}
