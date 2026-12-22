<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\CheckInTablet;
use App\ApiClient\CheckInTabletList;
use App\ApiClient\PendingCall;
use App\ApiClient\PointCheckInTabletRequest;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormFaults;
use App\Support\Api\ShownRefusal;
use App\Support\Hardware\TabletWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The card "Check-in tablets" on a class's page (docs/design.md HW-11), in the class's options that the teaching
 * card opens and on the admin's session page alike: every check-in tablet, read from `listSessionCheckInTablets`, by name, with
 * its location and status where the server gives them (only to a person who may see hardware), and Point
 * here on one that is available, Release behind its "are you sure" on one pointed here, with "Pointed
 * here" beside its name, and "In use" on one that is neither. No tablet: "No check-in tablets are set
 * up." Where the person may not point a tablet at the class (the list refused for its permission, or the
 * class not one they may reach), the card stays, with one Point a tablet drawn disabled and "You can't
 * point a tablet at this class." Any other refusal of the list is drawn in the server's words.
 *
 * Each press acts in place: it goes back to the page it was pressed on, named by its route
 * ({@see BACK_TO}), and redraws the card, the part {@see PART}. A refusal is drawn in the row of the
 * tablet pressed, or at the top of the card where that row is gone. Neither operation takes an
 * idempotency key: pointing a tablet pointed here already, or releasing one already released, changes
 * nothing.
 */
final readonly class CheckInTabletsCard
{
    /** The part the card is, which each of its presses redraws. */
    public const string PART = 'checkInTablets';

    /** The route's default that names the page a press goes back to. */
    public const string BACK_TO = 'backTo';

    /** @var array<string, string> The pages the card is drawn on, by the prefix of their routes: the route of each page, which takes `sessionId`; the teaching card's is its options, which hold the card. */
    public const array PAGES = ['portal.teaching' => 'portal.teaching.options', 'admin.sessions' => 'admin.sessions.show'];

    /** The refusals that say the person may not point a tablet at the class. */
    private const array REFUSED_POINTING = [RefusalCode::PermissionMissing, RefusalCode::ScopeExcludes, RefusalCode::NotFound];

    /** The start of the name a tablet's press is refused under. */
    private const string FORM = 'checkInTablet.';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  ApiClient  $api  The API, as the person signed in.
     * @param  FormOutcome  $outcome  Back to the page, with the sentence or the refusal.
     * @param  RefusalsForPeople  $refusals  A refusal of the list as a person reads it.
     * @param  Session  $session  What the last press left.
     * @param  UrlGenerator  $urls  The presses' addresses and the page's.
     */
    public function __construct(
        private ApiPool $pool,
        private ApiClient $api,
        private FormOutcome $outcome,
        private RefusalsForPeople $refusals,
        private Session $session,
        private UrlGenerator $urls,
    ) {}

    /**
     * The name a tablet's press is refused under, so its refusal is drawn in its row.
     *
     * @param  string  $hardwareId  The tablet.
     */
    public static function form(string $hardwareId): string
    {
        return self::FORM.$hardwareId;
    }

    /**
     * The tablets, added to the request's pool, as {@see of()} reads them.
     *
     * @param  string  $sessionId  The class.
     * @return PendingCall<CheckInTabletList>
     */
    public function ask(string $sessionId): PendingCall
    {
        return $this->pool->listSessionCheckInTablets($sessionId);
    }

    /**
     * What the card draws.
     *
     * @param  string  $sessionId  The class.
     * @param  string  $routes  The prefix of the page's routes, a key of {@see PAGES}.
     * @param  ?PendingCall<CheckInTabletList>  $asked  The tablets, asked ({@see ask()}); null to read them here.
     * @return array{pointRefused: bool, refused: ?ShownRefusal, pressRefused: ?ShownRefusal, tablets: list<array{id: string, name: string, location: ?string, status: ?string, pointedHere: bool, available: bool, point: ?string, release: ?string, refusal: ?ShownRefusal}>}
     */
    public function of(string $sessionId, string $routes, PendingCall|CheckInTabletList|null $asked = null): array
    {
        $faults = FormFaults::fromSession($this->session);
        $asked ??= $this->ask($sessionId);
        $read = $asked instanceof CheckInTabletList ? $asked : $asked->answer();
        if ($read instanceof Refusal) {
            $shown = $this->refusals->forPerson($read, 'listSessionCheckInTablets');
            $refusedPointing = in_array($shown->knownCode(), self::REFUSED_POINTING, true);

            return ['pointRefused' => $refusedPointing, 'refused' => $refusedPointing ? null : $shown, 'pressRefused' => null, 'tablets' => []];
        }
        $tablets = [];
        $drawn = [];
        foreach ($read->items as $tablet) {
            $at = ['sessionId' => $sessionId, 'hardwareId' => $tablet->hardwareId];
            $drawn[] = self::form($tablet->hardwareId);
            $tablets[] = [
                'id' => $tablet->hardwareId,
                'name' => $tablet->name,
                'location' => $tablet->location?->name,
                'status' => $tablet->status === null ? null : TabletWords::status($tablet->status),
                'pointedHere' => $tablet->pointedHere,
                'available' => $tablet->available && ! $tablet->pointedHere,
                'point' => $tablet->available && ! $tablet->pointedHere ? $this->urls->route($routes.'.checkInTablets.point', $at) : null,
                'release' => $tablet->pointedHere ? $this->urls->route($routes.'.checkInTablets.release', $at) : null,
                'refusal' => $faults->refusalFor(self::form($tablet->hardwareId)),
            ];
        }
        $form = $faults->form;
        $pressRefused = $form !== null && str_starts_with($form, self::FORM) && ! in_array($form, $drawn, true) ? $faults->refusal : null;

        return ['pointRefused' => false, 'refused' => null, 'pressRefused' => $pressRefused, 'tablets' => $tablets];
    }

    /**
     * Point an available tablet at the class, and go back to the page with what was done.
     *
     * @param  Request  $request  The form, and the route that names the page.
     * @param  string  $sessionId  The class.
     * @param  string  $hardwareId  The tablet.
     */
    public function point(Request $request, string $sessionId, string $hardwareId): RedirectResponse
    {
        $pointed = $this->api->pointCheckInTablet($sessionId, new PointCheckInTabletRequest($hardwareId));

        return $pointed instanceof CheckInTablet
            ? $this->outcome->shown($request, $this->back($request, $sessionId), self::PART)
            : $this->outcome->refused($request, $pointed, 'pointCheckInTablet', self::form($hardwareId), $this->back($request, $sessionId));
    }

    /**
     * Release a tablet pointed at the class, and go back to the page with what was done.
     *
     * @param  Request  $request  The form, and the route that names the page.
     * @param  string  $sessionId  The class.
     * @param  string  $hardwareId  The tablet.
     */
    public function release(Request $request, string $sessionId, string $hardwareId): RedirectResponse
    {
        $released = $this->api->releaseCheckInTablet($sessionId, $hardwareId);

        return $released === true
            ? $this->outcome->shown($request, $this->back($request, $sessionId), self::PART)
            : $this->outcome->refused($request, $released, 'releaseCheckInTablet', self::form($hardwareId), $this->back($request, $sessionId));
    }

    /**
     * The page the press was made on, by the route's default.
     *
     * @param  Request  $request  The press.
     * @param  string  $sessionId  The class.
     */
    private function back(Request $request, string $sessionId): string
    {
        $page = $request->route(self::BACK_TO);

        return $this->urls->route(is_string($page) && in_array($page, self::PAGES, true) ? $page : self::PAGES['portal.teaching'], ['sessionId' => $sessionId]);
    }
}
