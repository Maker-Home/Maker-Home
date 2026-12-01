<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarMeeting;
use App\ApiClient\CurrentToken;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\StartClassRequest;
use App\ApiClient\TimeEntry;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Services\Events\EarlyCheckIns;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The signed-in person's own time at one meeting of a class they teach, on the class's card
 * (docs/design.md POR-12, INS-2): the line the card draws above the scan panel, read from the class's
 * time entries at that meeting (`listEventTimeEntries`), which the server gives only for a class that is
 * timed, and Start class and End class, each calling its one operation for this person and this meeting and
 * going back to the card at it. End class is offered only where attendance cannot be submitted yet, as at a
 * meeting before the last: where it can, submitting the attendance ends the class. The server takes
 * its own moment and decides when a press is allowed; a refusal goes back with the server's words, kept
 * under the press's name, or with the dialog that confirms it is you where the second factor is needed
 * again ({@see FormOutcome}). Start class too early is answered `tooEarly`, and the card draws the confirm
 * box that sends it again with `allowEarly` ({@see EarlyCheckIns}); once so taken, the class is
 * remembered as confirmed early, as a check-in confirmed early is. Nothing here undoes a press.
 */
final readonly class TeachingTime
{
    /** The name Start class is refused under. */
    public const string START_FORM = 'startClass';

    /** The name End class is refused under. */
    public const string END_FORM = 'endClass';

    /** What the card says once Start class is taken. */
    public const string STARTED = 'Class started.';

    /** What the card says once End class is taken. */
    public const string ENDED = 'Class ended.';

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
     * The person's own time at the meeting: whether the class is timed, which is whether the list gives
     * any entry at all, and the line about the person's own entry: what is recorded, Start class while
     * attendance is not submitted and nothing is recorded yet, and End class once started where attendance
     * cannot be submitted yet: where it can, the combined submit button ends the class in its place.
     *
     * @param  CalendarEvent  $event  The class.
     * @param  CalendarMeeting  $meeting  The meeting the card shows.
     * @param  bool  $submittable  Whether attendance can be submitted now.
     * @return array{timed: bool, line: ?array{words: ?string, start: ?string, end: ?string}} The line null where the list gives no entry for the person, or cannot be read.
     */
    public function of(CalendarEvent $event, CalendarMeeting $meeting, bool $submittable): array
    {
        $entries = $this->entries($event->id, $meeting->id);
        $entry = $this->entry($entries, $meeting->id);
        if ($entry === null) {
            return ['timed' => $entries !== [], 'line' => null];
        }
        $submitted = $event->attendanceSubmittedAt !== null;
        $at = ['eventId' => $event->id, 'meetingId' => $meeting->id];

        return ['timed' => true, 'line' => [
            'words' => $this->words($entry, $submitted),
            'start' => ! $submitted && $entry->startedAt === null && $entry->stoppedAt === null ? $this->urls->route('portal.teaching.start', $at) : null,
            'end' => ! $submitted && ! $submittable && $entry->startedAt !== null && $entry->stoppedAt === null ? $this->urls->route('portal.teaching.end', $at) : null,
        ]];
    }

    /**
     * Start class (`startClass`), for the signed-in person at the meeting, with `allowEarly` where the form
     * confirms it or the class was confirmed early already.
     *
     * @param  Request  $request  The form.
     * @param  string  $eventId  The class.
     * @param  string  $meetingId  The meeting.
     */
    public function start(Request $request, string $eventId, string $meetingId): RedirectResponse
    {
        $token = $this->person->token();
        $early = $this->early->allowed($request, $meetingId);
        $answer = $token instanceof CurrentToken ? $this->api->startClass($meetingId, $token->person->id, new StartClassRequest($early ? true : Omitted::Field)) : ($token ?? PortalRefusals::unreadable());
        if ($early && $answer instanceof TimeEntry) {
            $this->early->remember($meetingId);
        }

        return $this->after($request, $answer, 'startClass', self::START_FORM, $eventId, $meetingId, self::STARTED);
    }

    /**
     * End class (`endClass`), for the signed-in person at the meeting.
     *
     * @param  Request  $request  The form.
     * @param  string  $eventId  The class.
     * @param  string  $meetingId  The meeting.
     */
    public function end(Request $request, string $eventId, string $meetingId): RedirectResponse
    {
        $token = $this->person->token();
        $answer = $token instanceof CurrentToken ? $this->api->endClass($meetingId, $token->person->id) : ($token ?? PortalRefusals::unreadable());

        return $this->after($request, $answer, 'endClass', self::END_FORM, $eventId, $meetingId, self::ENDED);
    }

    /**
     * The class's entries at the meeting, one page of them; none where the list cannot be read.
     *
     * @param  string  $eventId  The class.
     * @param  string  $meetingId  The meeting.
     * @return list<TimeEntry>
     */
    private function entries(string $eventId, string $meetingId): array
    {
        if ($this->person->id() === null) {
            return [];
        }
        $list = $this->pool->listEventTimeEntries($eventId, $meetingId)->answer();

        return $list instanceof Refusal ? [] : $list->items;
    }

    /**
     * The person's own entry among the meeting's, where there is one.
     *
     * @param  list<TimeEntry>  $entries  The meeting's entries.
     * @param  string  $meetingId  The meeting.
     */
    private function entry(array $entries, string $meetingId): ?TimeEntry
    {
        $personId = $this->person->id();
        foreach ($entries as $entry) {
            if ($entry->meetingId === $meetingId && $entry->instructor->id === $personId) {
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
     * missing as not recorded. The practice class draws it with its own times.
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
     * Back to the card at the meeting: with the refusal where there is one, and otherwise with what was done.
     *
     * @param  Request  $request  The form.
     * @param  TimeEntry|Refusal  $answer  The operation's answer.
     * @param  string  $operation  The operation, for the log.
     * @param  string  $form  The press's name.
     * @param  string  $eventId  The class.
     * @param  string  $meetingId  The meeting.
     * @param  string  $done  What the card says once it is taken.
     */
    private function after(Request $request, TimeEntry|Refusal $answer, string $operation, string $form, string $eventId, string $meetingId, string $done): RedirectResponse
    {
        $card = $this->urls->route('portal.teaching.meeting', ['eventId' => $eventId, 'meetingId' => $meetingId]);
        if ($answer instanceof Refusal) {
            return $this->outcome->refused($request, $answer, $operation, $form, $card);
        }

        return $this->outcome->done($request, $card, $done);
    }
}
