<?php

declare(strict_types=1);

namespace App\Services\Sessions\Practice;

use App\Contracts\People\PersonRepository;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\ProgramType;
use App\Enums\Sessions\SessionRegistration;
use App\Http\Resources\Calendar\SessionList;
use App\Services\Sessions\SessionDays;
use App\Support\Api\Caller;
use App\Support\Sessions\CalendarFilter;

/**
 * Where the practice session is listed (docs/design.md EVT-48): in the list of sessions filtered to the caller as
 * instructor, on a span that holds today, for a caller it is given ({@see PracticeAuthorization}), and in no other list.
 * The one join point of the practice session in an operation: the list of sessions adds its row here, on its first
 * page, in its place by its start among the page's rows, and counts it in the total.
 */
final readonly class PracticeSessions
{
    /**
     * @param  PracticeAuthorization  $authorization  Whether the caller is given the practice session.
     * @param  PracticeState  $states  What the caller pressed on it.
     * @param  PracticeResources  $resources  The class as a list's row answers it.
     * @param  PersonRepository  $people  The person who calls, who teaches it.
     * @param  SessionDays  $days  Today, where the organization is.
     */
    public function __construct(
        private PracticeAuthorization $authorization,
        private PracticeState $states,
        private PracticeResources $resources,
        private PersonRepository $people,
        private SessionDays $days,
    ) {}

    /**
     * A page of the list of sessions with the practice session's row where it is listed.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  CalendarFilter  $filter  The list's filters and span.
     * @param  SessionList  $page  The page as the list gives it.
     */
    public function withRow(Caller $caller, CalendarFilter $filter, SessionList $page): SessionList
    {
        $personId = $caller->signedInPersonId();
        if ($personId === null || $page->previousCursor !== null || $filter->instructorId !== $personId->value || ! $this->only($filter) || ! $this->holdsToday($filter) || ! $this->authorization->isAuthorized($caller)) {
            return $page;
        }
        $person = $this->people->find($personId->value);
        if ($person === null) {
            return $page;
        }
        $row = $this->resources->event($this->states->read($person->publicId()), $person, $this->days->now());
        $starts = $row->startsAt;
        $items = $page->items;
        $at = count($items);
        foreach ($items as $index => $item) {
            if ($item->startsAt > $starts) {
                $at = $index;

                break;
            }
        }
        array_splice($items, $at, 0, [$row]);

        return new SessionList($items, $page->nextCursor, $page->previousCursor, $page->totalSize === null ? null : $page->totalSize + 1, $page->totalSizeIsMore);
    }

    /**
     * Whether a list's filters, beside the instructor, would keep the practice session: a class for everyone, of
     * no program, category or area named, not a list of one's own registrations, of a run or of words searched.
     *
     * @param  CalendarFilter  $filter  The filters.
     */
    private function only(CalendarFilter $filter): bool
    {
        return $filter->categoryId === null && $filter->programId === null && $filter->areaId === null && $filter->firstOfRunId === null
            && $filter->needsTeacher === null && ! $filter->mine && $filter->words === [] && $filter->states === []
            && in_array($filter->type, [null, ProgramType::ClassProgram], true)
            && in_array($filter->audience, [null, ProgramAudience::Everyone], true)
            && in_array($filter->registration, [null, SessionRegistration::Here], true)
            && $filter->free !== false;
    }

    /**
     * Whether a list's span holds today, where the organization is.
     *
     * @param  CalendarFilter  $filter  The span.
     */
    private function holdsToday(CalendarFilter $filter): bool
    {
        $today = $this->days->dayOf($this->days->now());

        return ($filter->from === null || $filter->from <= $today) && ($filter->until === null || $filter->until >= $today);
    }
}
