<?php

declare(strict_types=1);

namespace App\Http\Controllers\Hardware\Tablet;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentIntegrationKey;
use App\ApiClient\Refusal;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\OperationPermission;
use App\Support\Hardware\TabletAnswers;
use App\Support\Hardware\TabletSigning;
use App\Support\Hardware\TabletState;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * `GET /hardware/tablet`: Sign an agreement at a check-in tablet that is not pointed at a session, full screen
 * with no menu, nothing a touch could follow and nothing of anyone (HW-11, HW-12, HW-7, AGR-5).
 *
 * The line under the heading reads the page again every half of the tablet's pace as the server answers it,
 * which is the tablet's heartbeat, so the tablet leaves for the session as soon as an instructor points it;
 * where the tablet's read of itself says it is pointed, it goes to that session's screen. The answer of the
 * last scan is cleared after its seconds, the scan field is always drawn empty, and a person with no badge or
 * pass is told to ask an admin. A read that is refused is said in the server's words in the line, and one not
 * answered for the stale time says signing is not working. Where the tablet's key may not make a request to
 * sign, the field is drawn disabled, no camera is opened, and the line says so; an opened camera is released
 * when a scan is sent and after a while untouched. The page is never stored.
 */
final readonly class ShowTablet
{
    /** The parts a scan to sign redraws: the answer and the scan panel. */
    public const string ANSWERED = 'tabletAnswer tabletScan';

    /** How long the camera stays open with nothing typed, pressed or touched, in seconds; it is released at once when a scan is sent. */
    public const int CAMERA_IDLE_SECONDS = 60;

    /** How the tablet's pages are kept: never. */
    public const string NOT_KEPT = 'no-store, private';

    /**
     * @param  TabletState  $state  The tablet's key and its read of itself.
     * @param  TabletAnswers  $answers  The answer of the last scan.
     * @param  TabletSigning  $signing  A code to sign left too long, dropped.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  UrlGenerator  $urls  The class's screen and the scan's address.
     */
    public function __construct(
        private TabletState $state,
        private TabletAnswers $answers,
        private TabletSigning $signing,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response|RedirectResponse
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
        if (! $current instanceof Refusal && $current->hardware?->pointedAt !== null) {
            return new RedirectResponse($this->urls->route('hardware.tablet.session', ['sessionId' => $current->hardware->pointedAt->sessionId]), 303);
        }

        return $this->signScreen($api, $current, null, null);
    }

    /**
     * "Sign an agreement": for the tablet itself, or for the class it is pointed at, with the way back to
     * the class's screen.
     *
     * @param  CurrentIntegrationKey|Refusal  $current  The tablet's read of itself, or its refusal.
     * @param  ?string  $sessionId  The class it is pointed at; null for the tablet's own page.
     * @param  ?string  $title  The class's title, where it is known.
     */
    public function signScreen(ApiClient $api, CurrentIntegrationKey|Refusal $current, ?string $sessionId, ?string $title): Response
    {
        $time = new OrganizationTime($api);

        return new Response($this->views->make('hardware.tablet.sign', [
            'refusal' => $current instanceof Refusal ? $this->refusals->forPerson($current, 'readCurrentIntegrationKey') : null,
            'readAgain' => ShowTabletSession::readAgain($current instanceof Refusal ? $this->state->pace() : $current->heartbeatIntervalSeconds),
            'takesSignatures' => $current instanceof Refusal || in_array(OperationPermission::of('createHardwareSignatureRequest'), $current->grantedPermissions, true),
            'answer' => $this->answers->shown(),
            'scanAction' => $sessionId === null
                ? $this->urls->route('hardware.tablet.signScan')
                : $this->urls->route('hardware.tablet.agreements.scan', ['sessionId' => $sessionId]),
            'back' => $sessionId === null ? null : ['action' => $this->urls->route('hardware.tablet.session', ['sessionId' => $sessionId]), 'title' => $title],
            'siteName' => $time->name(),
            'organizationLogo' => $time->logo($time->name()),
        ])->render(), 200, ['Cache-Control' => self::NOT_KEPT]);
    }
}
