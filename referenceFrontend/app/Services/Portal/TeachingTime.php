<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\ApiClient\ApiClient;
use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarMeeting;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\ApiClient\TimeEntry;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The signed-in person's own time at one meeting of a class they teach, on the class's card
 * (docs/design.md POR-12, INS-2): the line the card draws above the scan panel, read from the class's
 * time entries at that meeting (`listEventTimeEntries`), and Start class and End class, each calling its
 * one operation for this person and this meeting and going back to the card at it. The server takes its
 * own moment and decides when a press is allowed; a refusal goes back with the server's words, kept
 * under the press's name, or with the dialog that confirms it is you where the second factor is needed
 * again ({@see FormOutcome}). Nothing here undoes a press.
 */
final readonly class TeachingTime
{
    /** The name Start class is refused under. */
    public const string START_FORM = 'startClass';

    /** The name End class is refused under. */
    public const string END_FORM = 'endClass';

    /** What is said for a time not recorded once attendance is submitted. */
    private const string NOT_RECORDED = 'Not recorded. The scheduled time stands.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $person  Who is signed in, read once a request.
     * @param  OrganizationTime  $organization  The time zone every time is shown in.
     * @param  UrlGenerator  $urls  The card's routes.
     * @param  FormOutcome  $outcome  Back to the card, with a refusal or the dialog.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $person,
        private OrganizationTime $organization,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * The line about the person's own time at the meeting: what is recorded, and Start class or End
     * class while attendance is not submitted and that press is still to make.
     *
     * @param  CalendarEvent  $event  The class.
     * @param  CalendarMeeting  $meeting  The meeting the card shows.
     * @return ?array{words: ?string, start: ?string, end: ?string} Null where the list gives no entry for the person, or cannot be read.
     */
    public function line(CalendarEvent $event, CalendarMeeting $meeting): ?array
    {
        $entry = $this->entry($event->id, $meeting->id);
        if ($entry === null) {
            return null;
        }
        $submitted = $event->attendanceSubmittedAt !== null;
        $at = ['eventId' => $event->id, 'meetingId' => $meeting->id];

        return [
            'words' => $this->words($entry, $submitted),
            'start' => ! $submitted && $entry->startedAt === null && $entry->stoppedAt === null ? $this->urls->route('portal.teaching.start', $at) : null,
            'end' => ! $submitted && $entry->startedAt !== null && $entry->stoppedAt === null ? $this->urls->route('portal.teaching.end', $at) : null,
        ];
    }

    /**
     * Start class (`startClass`), for the signed-in person at the meeting.
     *
     * @param  Request  $request  The form.
     * @param  string  $eventId  The class.
     * @param  string  $meetingId  The meeting.
     */
    public function start(Request $request, string $eventId, string $meetingId): RedirectResponse
    {
        $token = $this->person->token();
        $answer = $token instanceof CurrentToken ? $this->api->startClass($meetingId, $token->personId) : ($token ?? PortalRefusals::unreadable());

        return $this->after($request, $answer, 'startClass', self::START_FORM, $eventId, $meetingId);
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
        $answer = $token instanceof CurrentToken ? $this->api->endClass($meetingId, $token->personId) : ($token ?? PortalRefusals::unreadable());

        return $this->after($request, $answer, 'endClass', self::END_FORM, $eventId, $meetingId);
    }

    /**
     * The person's own entry at the meeting, where the list gives one.
     *
     * @param  string  $eventId  The class.
     * @param  string  $meetingId  The meeting.
     */
    private function entry(string $eventId, string $meetingId): ?TimeEntry
    {
        $personId = $this->person->id();
        if ($personId === null) {
            return null;
        }
        $list = $this->api->listEventTimeEntries($eventId, $meetingId);
        if ($list instanceof Refusal) {
            return null;
        }
        foreach ($list->items as $entry) {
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
        $zone = $this->organization->zone();
        $started = $entry->startedAt?->setTimezone($zone)->format('g:i a');
        $ended = $entry->stoppedAt?->setTimezone($zone)->format('g:i a');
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
     * Back to the card at the meeting: with the refusal where there is one.
     *
     * @param  Request  $request  The form.
     * @param  TimeEntry|Refusal  $answer  The operation's answer.
     * @param  string  $operation  The operation, for the log.
     * @param  string  $form  The press's name.
     * @param  string  $eventId  The class.
     * @param  string  $meetingId  The meeting.
     */
    private function after(Request $request, TimeEntry|Refusal $answer, string $operation, string $form, string $eventId, string $meetingId): RedirectResponse
    {
        $card = $this->urls->route('portal.teaching.meeting', ['eventId' => $eventId, 'meetingId' => $meetingId]);
        if ($answer instanceof Refusal) {
            return $this->outcome->refused($request, $answer, $operation, $form, $card);
        }

        return new RedirectResponse($card, 303);
    }
}
