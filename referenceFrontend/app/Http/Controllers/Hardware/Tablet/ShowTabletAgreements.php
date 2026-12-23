<?php

declare(strict_types=1);

namespace App\Http\Controllers\Hardware\Tablet;

use App\ApiClient\Refusal;
use App\Support\Hardware\TabletSigning;
use App\Support\Hardware\TabletState;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * `GET /hardware/tablet/{sessionId}/agreements`: Sign an agreement at a check-in tablet pointed at a session,
 * for a person who is not there for the session (HW-11, HW-12, AGR-5).
 *
 * It is the tablet's own screen with a way back to the session's screen, which the page takes by itself after
 * its idle time with nothing typed, pressed or touched. Once the tablet is not pointed at this session, the
 * read, the heartbeat's too, is answered with the tablet's own page, which the browser then loads whole. The
 * page is never stored.
 */
final readonly class ShowTabletAgreements
{
    /** How long the screen waits with nothing typed, pressed or touched before it goes back to the class, in seconds. */
    public const int IDLE_SECONDS = 60;

    /**
     * @param  TabletState  $state  The tablet's key and its read of itself.
     * @param  TabletSigning  $signing  A code to sign left too long, dropped.
     */
    public function __construct(
        private TabletState $state,
        private TabletSigning $signing,
        private ShowTablet $screen,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     */
    public function __invoke(string $sessionId): Response|RedirectResponse
    {
        $this->signing->dropRunOut();
        $api = $this->state->client();
        if ($api === null) {
            return $this->state->setUp();
        }
        $current = $this->state->read($api);
        if ($current instanceof RedirectResponse) {
            return $current;
        }
        if (! $current instanceof Refusal && $current->hardware?->pointedAt?->sessionId !== $sessionId) {
            return new RedirectResponse($this->urls->route('hardware.tablet'), 303);
        }

        return $this->screen->signScreen($api, $current, $sessionId, $current instanceof Refusal ? null : $current->hardware->pointedAt->title);
    }
}
