<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Enums\EventChangeRequests\EventChangeRequestType;
use App\Enums\Events\EventType;
use App\Models\EventChangeRequests\EventChangeRequest;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Services\EventChangeRequests\EventChangeRequestReader;
use App\Services\EventChangeRequests\EventChangeRequests;
use App\Services\Events\EventBook;
use App\Services\Events\EventInstructors;
use App\Services\Events\EventLists;
use App\Services\Events\EventRules;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\EventChangeRequests\EventChangeRequestAsk;
use App\Support\Events\CalendarFilter;
use App\Support\Events\MeetingInput;
use App\Support\Refusal;

/**
 * The chapter of requests to move or cancel a class (docs/design.md EVT-11), made at the real now through
 * the class change requests part, as an instructor would ask on the portal: the sample member who teaches
 * the class after next ({@see InstructorSamples}) asks for a class they teach, one not started where there is
 * one, to be moved a week on, so the events role's queue of requests from instructors holds one waiting. Where
 * a class of theirs has a request waiting already, nothing more is asked, so a second load on the same day
 * adds nothing.
 */
final readonly class EventChangeRequestSamples implements SampleChapter
{
    /** The roster number of the sample member who asks, the one who teaches the class after next. */
    private const int ASKER = 2;

    /** How many days ahead the classes are looked for, as far as the instructors' chapter looks. */
    private const int DAYS_AHEAD = 60;

    /** Why they ask. */
    private const string REASON = 'I am away at a conference that week. The same evening a week later suits me.';

    /**
     * @param  EventChangeRequests  $requests  Makes the request.
     * @param  EventChangeRequestReader  $reader  The requests there already.
     * @param  EventLists  $lists  The calendar, for the classes.
     * @param  EventInstructors  $instructors  Which classes the person teaches now.
     * @param  EventBook  $book  Each class's meetings.
     * @param  EventRules  $rules  Whether a class's course states how long a meeting is.
     */
    public function __construct(
        private EventChangeRequests $requests,
        private EventChangeRequestReader $reader,
        private EventLists $lists,
        private EventInstructors $instructors,
        private EventBook $book,
        private EventRules $rules,
    ) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'eventChangeRequests';
    }

    /**
     * What it holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'requests from instructors to move a class';
    }

    /**
     * Nothing is made at the start of the walk.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function start(SampleContext $context): int
    {
        return 0;
    }

    /**
     * Nothing is done through the walk.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    #[\Override]
    public function actions(SampleContext $context): array
    {
        return [];
    }

    /**
     * Ask for a class the sample instructor teaches, one not started where there is one, to be moved a week on,
     * where no class of theirs has one waiting.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        $person = $context->people[self::ASKER] ?? null;
        if ($person === null) {
            return 0;
        }
        $from = $context->today();
        $filter = new CalendarFilter($from, $context->dayOf($context->morningOf($from)->modify('+'.self::DAYS_AHEAD.' days')), type: EventType::ClassOfCourse, comingOnly: true);
        $found = array_values(array_filter(AreaSamples::every(fn (PageRequest $page): Page|Refusal => $this->lists->calendar($filter, true, $page)), static fn (Event $event): bool => $event->canceled_at === null));
        $taught = $this->instructors->taughtBy($person, $found);
        if ($taught === [] || $this->reader->pendingOf($taught) !== []) {
            return 0;
        }
        $meetings = $this->book->meetingsOf($found);
        $classes = array_values(array_filter($found, static fn (Event $event): bool => in_array($event->id, $taught, true) && ($meetings[$event->id] ?? []) !== []));
        // One not started yet is asked of first; where a load finds only one under way, that one is moved.
        usort($classes, static fn (Event $one, Event $other): int => [$meetings[$one->id][0]->starts_at->toDateTimeImmutable() <= $context->now, $one->id] <=> [$meetings[$other->id][0]->starts_at->toDateTimeImmutable() <= $context->now, $other->id]);
        foreach (array_slice($classes, 0, 1) as $event) {
            // Where the course states how long a meeting is, the end is left out, as an instructor's is.
            $ends = $this->rules->one($event)->lengthSeconds === null;
            $moved = array_map(static fn (EventMeeting $meeting): MeetingInput => new MeetingInput($meeting->public_id, $meeting->starts_at->addDays(7)->toDateTimeImmutable(), $ends ? $meeting->ends_at->addDays(7)->toDateTimeImmutable() : null), $meetings[$event->id]);
            $asked = $this->requests->request($event, $person, new EventChangeRequestAsk(EventChangeRequestType::Move, self::REASON, $moved));

            return $asked instanceof EventChangeRequest ? 1 : 0;
        }

        return 0;
    }
}
