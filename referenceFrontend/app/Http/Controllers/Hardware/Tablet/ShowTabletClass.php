<?php

declare(strict_types=1);

namespace App\Http\Controllers\Hardware\Tablet;

use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RegistrationMatch;
use App\Enums\PageReason;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\AnswersWith;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use App\Support\Hardware\TabletAnswers;
use App\Support\Hardware\TabletSigning;
use App\Support\Hardware\TabletState;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /hardware/tablet/{eventId}`: a check-in tablet pointed at a class, at the door (docs/design.md
 * HW-11, EVT-9, HW-7), full screen with no menu and nothing a touch could follow away from check-in. The
 * class's title as the heading, and nothing of its people: no roster, no count. Under it "Scan your
 * badge or pass", with the scan panel (the camera, where the browser can open one, and the field a desk
 * scanner types into, which the camera's code is put into too), then "Or type your name", one field.
 *
 * `POST` to the same address is that field's search ({@see self::search()}), answered with this page,
 * so a name typed is never in an address and never kept: public/assets/hardware/tablet.js asks
 * public/assets/parts.js to redraw the matches and the answer from it as the person types, and with
 * script off Enter draws the page with them. A search draws no answer, so any key typed clears the line
 * of the last press at once. The matches stay good for {@see MATCHES_SECONDS} from their last drawing,
 * and the kit then draws them empty (data-mh-good-for). From the
 * third letter, spaces and hyphens not counted, the matches are `searchEventRegistrations`' answer, each
 * a large button with the name alone that checks the person in; fewer letters draw nothing, and no match
 * says to ask the instructor.
 *
 * The answer of the last press ({@see TabletAnswers}) stands in its own part, which the page clears after
 * its seconds (data-mh-good-for). The line under the heading reads the page again every half of the
 * tablet's pace as the server answers it, the tablet's heartbeat; once the tablet is no longer pointed
 * at this class (its window ended, or it was released), the read is answered with the tablet's own
 * page's address, which the browser then loads whole. A read that is refused is said in the server's
 * words in that line, and one not answered for {@see STALE_SECONDS} says check-in is not working.
 *
 * Under the matches, "Not here for {class}?" leads to the class's "Sign an agreement"
 * ({@see ShowTabletAgreements}), for a person who came to sign and not for the class. The page is never
 * stored.
 */
#[AnswersWith(PageReason::FlowStep)]
final readonly class ShowTabletClass
{
    /** The line under the heading, which reads the page again. */
    public const string STATUS = 'tabletStatus';

    /** The answer of the last press. */
    public const string ANSWER = 'tabletAnswer';

    /** The scan panel, with the field a desk scanner types into. */
    public const string SCAN = 'tabletScan';

    /** The name's field. */
    public const string SEARCH = 'tabletSearch';

    /** The names that match what was typed. */
    public const string MATCHES = 'tabletMatches';

    /** The parts a check-in redraws, by a scan or by a name: the answer, the scan panel, and the name's field and its matches, cleared. */
    public const string ANSWERED = 'tabletAnswer tabletScan tabletSearch tabletMatches';

    /** How long the matches stay drawn without being drawn again, in seconds. */
    public const int MATCHES_SECONDS = 30;

    /** The name's field, as the form sends it. */
    public const string NAME_FIELD = 'name';

    /** The fewest letters of a name searched for, spaces and hyphens not counted, as the server counts them. */
    public const int FEWEST_LETTERS = 3;

    /** The most characters of a name sent. */
    public const int LONGEST_NAME = 100;

    /** How long the line stays good without a read answered, in seconds, before it says check-in is not working. */
    public const int STALE_SECONDS = 300;

    /** The pace the page reads at, in seconds, where the server has not answered the tablet's pace yet. */
    public const int DEFAULT_PACE_SECONDS = 60;

    /**
     * @param  TabletState  $state  The tablet's key and its read of itself.
     * @param  TabletAnswers  $answers  The answer of the last press.
     * @param  TabletSigning  $signing  A code to sign left too long, dropped.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  IdempotencyKeys  $keys  The key each name's press carries.
     * @param  UrlGenerator  $urls  The presses' addresses, the tablet's own page and the class's "Sign an agreement".
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private TabletState $state,
        private TabletAnswers $answers,
        private TabletSigning $signing,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * How often a tablet's page reads itself again, in seconds: every half of its pace, or of
     * {@see DEFAULT_PACE_SECONDS} where none was answered.
     *
     * @param  ?int  $pace  The tablet's pace in seconds.
     */
    public static function readAgain(?int $pace): int
    {
        return max(1, intdiv($pace ?? self::DEFAULT_PACE_SECONDS, 2));
    }

    /**
     * What is counted toward the fewest letters of a name: what was typed with its spaces and hyphens taken out.
     *
     * @param  string  $typed  What was typed.
     */
    public static function letters(string $typed): int
    {
        return mb_strlen((string) preg_replace('/[\s\-]+/u', '', $typed));
    }

    /**
     * The page.
     *
     * @param  Request  $request  The request; a POST carries the name typed.
     * @param  string  $eventId  The class, from the path.
     */
    public function __invoke(Request $request, string $eventId): Response|RedirectResponse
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
        if (! $current instanceof Refusal && $current->hardware?->pointedAt?->eventId !== $eventId) {
            return new RedirectResponse($this->urls->route('hardware.tablet'), 303);
        }
        $searched = $request->isMethod('POST');
        $matches = $searched ? $this->search($request, $eventId) : null;
        $answer = $searched ? null : $this->answers->shown();

        return new Response($this->views->make('hardware.tablet.class', [
            'title' => $current instanceof Refusal ? null : $current->hardware->pointedAt->title,
            'refusal' => $current instanceof Refusal ? $this->refusals->forPerson($current, 'readCurrentIntegrationKey') : null,
            'readAgain' => self::readAgain($current instanceof Refusal ? $this->state->pace() : $current->heartbeatIntervalSeconds),
            'answer' => $answer,
            'signAction' => $answer !== null && $answer['checkInId'] !== null
                ? $this->urls->route('hardware.tablet.signatureRequests', ['eventId' => $eventId, 'eventCheckInId' => $answer['checkInId']]) : null,
            'signKey' => $answer !== null && $answer['checkInId'] !== null ? $this->keys->forForm($request, 'tabletSign') : null,
            'scanAction' => $this->urls->route('hardware.tablet.scan', ['eventId' => $eventId]),
            'searchAction' => $this->urls->route('hardware.tablet.class', ['eventId' => $eventId]),
            'matches' => $matches,
            'agreements' => $this->urls->route('hardware.tablet.agreements', ['eventId' => $eventId]),
            'siteName' => (new OrganizationTime($api))->name(),
        ])->render(), 200, ['Cache-Control' => ShowTablet::NOT_KEPT]);
    }

    /**
     * The matches for the name typed, for this page alone: null where fewer than the fewest letters were
     * typed, so nothing is drawn; each match's name and the press that checks them in, with its own key;
     * or the server's refusal. What was typed is passed on and kept nowhere.
     *
     * @param  Request  $request  The form, with the name typed.
     * @param  string  $eventId  The class.
     * @return list<array{name: string, action: string, key: string, id: string}>|ShownRefusal|null
     */
    private function search(Request $request, string $eventId): array|ShownRefusal|null
    {
        $typed = trim(mb_substr(FormInput::text($request, self::NAME_FIELD), 0, self::LONGEST_NAME));
        $api = $this->state->client();
        if ($api === null || self::letters($typed) < self::FEWEST_LETTERS) {
            return null;
        }
        $found = $api->searchEventRegistrations($eventId, $typed);
        if ($found instanceof Refusal) {
            $shown = $this->refusals->forPerson($found, 'searchEventRegistrations');

            return $shown->knownCode() === RefusalCode::Malformed ? null : $shown;
        }

        return array_map(fn (RegistrationMatch $match): array => [
            'name' => $match->name,
            'id' => $match->registrationId,
            'action' => $this->urls->route('hardware.tablet.checkIn', ['eventId' => $eventId, 'eventRegistrationId' => $match->registrationId]),
            'key' => $this->keys->forForm($request, 'tabletCheckIn.'.$match->registrationId),
        ], $found->items);
    }
}
