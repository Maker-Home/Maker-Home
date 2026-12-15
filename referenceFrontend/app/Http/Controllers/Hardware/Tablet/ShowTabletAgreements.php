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
 * `GET /hardware/tablet/{sessionId}/agreements`: "Sign an agreement" at a check-in tablet pointed at a
 * class (docs/design.md HW-11, HW-12, AGR-5), for a person who is not there for the class: the tablet's
 * own screen ({@see ShowTablet::signScreen()}), with "Back to {class}" under the scan, which goes to the
 * class's screen, and which the page sends by itself after {@see IDLE_SECONDS} with nothing typed,
 * pressed or touched, so the tablet goes back to its class. Once the tablet is no longer pointed at
 * this class, the read, the heartbeat's too, is answered with the tablet's own page, which the browser
 * then loads whole. The page is never stored.
 */
final readonly class ShowTabletAgreements
{
    /** How long the screen waits with nothing typed, pressed or touched before it goes back to the class, in seconds. */
    public const int IDLE_SECONDS = 60;

    /**
     * @param  TabletState  $state  The tablet's key and its read of itself.
     * @param  TabletSigning  $signing  A code to sign left too long, dropped.
     * @param  ShowTablet  $screen  The screen.
     * @param  UrlGenerator  $urls  The tablet's own page.
     */
    public function __construct(
        private TabletState $state,
        private TabletSigning $signing,
        private ShowTablet $screen,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  string  $sessionId  The class, from the path.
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
