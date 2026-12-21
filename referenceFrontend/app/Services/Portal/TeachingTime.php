<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\CurrentToken;
use App\ApiClient\Omitted;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\ApiClient\Session;
use App\ApiClient\StartTimeEntryRequest;
use App\ApiClient\TimeEntry;
use App\ApiClient\TimeEntryList;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Services\Sessions\EarlyCheckIns;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The signed-in person's own time at a class they teach, on the class's card (docs/design.md POR-12,
 * INS-2): the line the card draws above the scan panel, read from the class's time entries
 * (`listSessionTimeEntries`), which the server gives only for a class that is timed, and Start class and End
 * class, each calling its one operation for this person and this class and going back to the card. End
 * class is offered only where attendance cannot be submitted yet: where it can, submitting the attendance
 * ends the class. The server takes
 * its own moment and decides when a press is allowed; a refusal goes back with the server's words, kept
 * under the press's name, or with the dialog that confirms it is you where the second factor is needed
 * again ({@see FormOutcome}). Start class too early is answered `tooEarly`, and the card draws the confirm
 * box that sends it again with `allowEarly` ({@see EarlyCheckIns}); once so taken, the class is
 * remembered as confirmed early, as a check-in confirmed early is. Nothing here undoes a press.
 */
final readonly class TeachingTime
{
    /** The name Start class is refused under. */
    public const string START_FORM = 'startTimeEntry';

    /** The name End class is refused under. */
    public const string END_FORM = 'endTimeEntry';

    /** What the card says once Start class is taken. */
    public const string STARTED = 'Class started';

    /** What the card says once End class is taken. */
    public const string ENDED = 'Class ended';

    /** What is said for a time not recorded once attendance is submitted. */
    private const string NOT_RECORDED = 'Not recorded. The scheduled time stands.';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $person  Who is signed in, read once a request.
     * @param  OrganizationTime  $organization  The time zone every time is shown in.
     * @param  UrlGenerator  $urls  The card's routes.
     * @param  FormOutcome  $outcome  Back to the card, with a refusal or the dialog.
     * @param  EarlyCheckIns  $early  Whether the class was confirmed early.
     */
    public function __construct(
        private ApiPool $pool,
        private ApiClient $api,
        private CurrentPerson $person,
        private OrganizationTime $organization,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private EarlyCheckIns $early,
    ) {}

    /**
     * The person's own time at the class: whether the class is timed, which is whether the list gives
     * any entry at all, and the line about the person's own entry: what is recorded, Start class while
     * attendance is not submitted and nothing is recorded yet, and End class once started where attendance
     * cannot be submitted yet: where it can, the combined submit button ends the class in its place.
     *
     * @param  Session  $session  The class.
     * @param  bool  $submittable  Whether attendance can be submitted now.
     * @param  ?PendingCall<TimeEntryList>  $asked  Its entries, asked already ({@see ask()}); null to ask them now.
     * @return array{timed: bool, line: ?array{words: ?string, start: ?string, end: ?string, startedAt: ?\DateTimeImmutable, endedAt: ?\DateTimeImmutable}} The line null where the list gives no entry for the person, or cannot be read; with when Start class and End class were pressed, null for not yet.
     */
    public function of(Session $session, bool $submittable, ?PendingCall $asked = null): array
    {
        $entries = $this->entries($session->id, $asked);
        $entry = $this->entry($entries);
        if ($entry === null) {
            return ['timed' => $entries !== [], 'line' => null];
        }
        $submitted = $session->attendanceSubmittedAt !== null;
        $at = ['sessionId' => $session->id];

        return ['timed' => true, 'line' => [
            'words' => $this->words($entry, $submitted),
            'start' => ! $submitted && $entry->startedAt === null && $entry->stoppedAt === null ? $this->urls->route('portal.teaching.start', $at) : null,
            'end' => ! $submitted && ! $submittable && $entry->startedAt !== null && $entry->stoppedAt === null ? $this->urls->route('portal.teaching.end', $at) : null,
            'startedAt' => $entry->startedAt,
            'endedAt' => $entry->stoppedAt,
        ]];
    }

    /**
     * Start class (`startTimeEntry`), for the signed-in person, with `allowEarly` where the form
     * confirms it or the class was confirmed early already.
     *
     * @param  Request  $request  The form.
     * @param  string  $sessionId  The class.
     */
    public function start(Request $request, string $sessionId): RedirectResponse
    {
        $token = $this->person->token();
        $early = $this->early->allowed($request, $sessionId);
        $result = $token instanceof CurrentToken ? $this->api->startTimeEntry($sessionId, $token->person->id, new StartTimeEntryRequest($early ? true : Omitted::Field)) : ($token ?? PortalRefusals::unreadable());
        if ($early && $result instanceof TimeEntry) {
            $this->early->remember($sessionId);
        }

        return $this->after($request, $result, 'startTimeEntry', self::START_FORM, $sessionId, self::STARTED);
    }

    /**
     * End class (`endTimeEntry`), for the signed-in person.
     *
     * @param  Request  $request  The form.
     * @param  string  $sessionId  The class.
     */
    public function end(Request $request, string $sessionId): RedirectResponse
    {
        $token = $this->person->token();
        $result = $token instanceof CurrentToken ? $this->api->endTimeEntry($sessionId, $token->person->id) : ($token ?? PortalRefusals::unreadable());

        return $this->after($request, $result, 'endTimeEntry', self::END_FORM, $sessionId, self::ENDED);
    }

    /**
     * The class's entries, asked together with whatever else the page asks before it answers any; null for
     * a caller nobody signed in, who has none.
     *
     * @param  string  $sessionId  The class.
     * @return ?PendingCall<TimeEntryList>
     */
    public function ask(string $sessionId): ?PendingCall
    {
        return $this->person->id() === null ? null : $this->pool->listSessionTimeEntries($sessionId);
    }

    /**
     * The class's entries, one page of them; none where the list cannot be read.
     *
     * @param  string  $sessionId  The class.
     * @param  ?PendingCall<TimeEntryList>  $asked  Its entries, asked already; null to ask them now.
     * @return list<TimeEntry>
     */
    private function entries(string $sessionId, ?PendingCall $asked): array
    {
        if ($this->person->id() === null) {
            return [];
        }
        $list = ($asked ?? $this->pool->listSessionTimeEntries($sessionId))->answer();

        return $list instanceof Refusal ? [] : $list->items;
    }

    /**
     * The person's own entry among the class's, where there is one.
     *
     * @param  list<TimeEntry>  $entries  The class's entries.
     */
    private function entry(array $entries): ?TimeEntry
    {
        $personId = $this->person->id();
        foreach ($entries as $entry) {
            if ($entry->instructor->id === $personId) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * What the line says of the times: each recorded, and once attendance is submitted, each missing as
     * not recorded. A stop with no start says the start was not recorded.
     *
     * @param  TimeEntry  $entry  The person's entry.
     * @param  bool  $submitted  Whether the class's attendance is submitted.
     */
    private function words(TimeEntry $entry, bool $submitted): ?string
    {
        return self::timesWords($entry->startedAt, $entry->stoppedAt, $submitted, $this->organization->zone());
    }

    /**
     * What the line says of a start and a stop: each recorded, and once attendance is submitted, each
     * missing as not recorded.
     *
     * @param  ?\DateTimeImmutable  $startedAt  The start recorded; null for none.
     * @param  ?\DateTimeImmutable  $stoppedAt  The stop recorded; null for none.
     * @param  bool  $submitted  Whether the class's attendance is submitted.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    public static function timesWords(?\DateTimeImmutable $startedAt, ?\DateTimeImmutable $stoppedAt, bool $submitted, \DateTimeZone $zone): ?string
    {
        $started = $startedAt?->setTimezone($zone)->format('g:i a');
        $ended = $stoppedAt?->setTimezone($zone)->format('g:i a');
        if ($started === null && $ended !== null) {
            return 'Start not recorded. Ended '.$ended.'.';
        }
        $said = [];
        if ($started !== null) {
            $said[] = 'Started '.$started.($ended === null && ! $submitted ? '' : '.');
        }
        if ($ended !== null) {
            $said[] = 'Ended '.$ended.'.';
        } elseif ($submitted) {
            $said[] = self::NOT_RECORDED;
        }

        return $said === [] ? null : implode(' ', $said);
    }

    /**
     * Back to the card: with the refusal where there is one, and otherwise with what was done.
     *
     * @param  Request  $request  The form.
     * @param  TimeEntry|Refusal  $result  The operation's answer.
     * @param  string  $operation  The operation, for the log.
     * @param  string  $form  The press's name.
     * @param  string  $sessionId  The class.
     * @param  string  $done  What the card says once it is taken.
     */
    private function after(Request $request, TimeEntry|Refusal $result, string $operation, string $form, string $sessionId, string $done): RedirectResponse
    {
        $card = $this->urls->route('portal.teaching.session', ['sessionId' => $sessionId]);
        if ($result instanceof Refusal) {
            return $this->outcome->refused($request, $result, $operation, $form, $card);
        }

        return $this->outcome->done($request, $card, $done);
    }
}
