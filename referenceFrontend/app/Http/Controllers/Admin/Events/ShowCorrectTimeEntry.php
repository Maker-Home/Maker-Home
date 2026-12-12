<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\Refusal;
use App\ApiClient\TimeEntry;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/events/{eventId}/attendance/meetings/{meetingId}/timeEntries/{personId}`: the form that
 * corrects when an instructor started and stopped one meeting of a class (docs/design.md INS-2,
 * `correctTimeEntry`). The meeting, the instructor and the scheduled times are facts, with the last
 * correction's reason, who made it and when, where there was one; Started and Ended are each a date and
 * a time in the organization's time zone, filled with what is recorded and empty for not recorded; and the
 * reason. It is a form's own page, which the Class time card opens in a modal. The entry is the one the
 * class's list answers for that meeting and person; one it does not answer is not found here either.
 */
final readonly class ShowCorrectTimeEntry
{
    /** The page's title. */
    public const string TITLE = 'Correct class time';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ClassTimeCard  $card  The class's entries, and how one is shown.
     * @param  AdminResponses  $responses  The page when the API refuses the list.
     * @param  OrganizationTime  $organization  The zone the times are shown and typed in.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ClassTimeCard $card,
        private AdminResponses $responses,
        private OrganizationTime $organization,
        private Factory $views,
    ) {}

    /**
     * The form.
     *
     * @param  string  $eventId  The class, from the path.
     * @param  string  $meetingId  The meeting, from the path.
     * @param  string  $personId  The instructor, from the path.
     *
     * @throws NotFoundHttpException For an instructor the meeting's list does not answer.
     */
    public function __invoke(string $eventId, string $meetingId, string $personId): Response
    {
        $this->access->token();
        $entries = $this->card->entries($eventId, $meetingId);
        if ($entries instanceof Refusal) {
            return $this->responses->refusedPage($entries, 'listEventTimeEntries', self::TITLE);
        }
        $found = array_values(array_filter($entries, static fn (TimeEntry $entry): bool => $entry->meetingId === $meetingId && $entry->instructor->id === $personId));
        if ($found === []) {
            throw new NotFoundHttpException('The meeting has no such instructor.');
        }
        $entry = $found[0];

        return new Response($this->views->make('admin.events.correctTime', [
            'entry' => $entry,
            'shown' => ClassTimeCard::shown($entry, $this->organization->zone()),
            'started' => $this->organization->forField($entry->startedAt),
            'stopped' => $this->organization->forField($entry->stoppedAt),
            'corrected' => $entry->correction === null ? null : [
                $entry->correction->reason,
                ($entry->correction->correctedBy === null ? '' : $entry->correction->correctedBy->name.', ').$this->organization->show($entry->correction->correctedAt),
            ],
            'eventId' => $eventId,
        ])->render());
    }
}
