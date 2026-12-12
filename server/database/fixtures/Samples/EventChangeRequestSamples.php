<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Enums\EventChangeRequests\EventChangeRequestType;
use App\Enums\Events\EventType;
use App\Models\Areas\Area;
use App\Models\EventChangeRequests\EventChangeRequest;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Services\EventChangeRequests\ClassSignUps;
use App\Services\EventChangeRequests\EventChangeRequestReader;
use App\Services\EventChangeRequests\EventChangeRequests;
use App\Services\Events\EventDays;
use App\Services\Events\EventInstructors;
use App\Services\Events\EventLists;
use App\Services\Events\EventRepository;
use App\Services\Events\EventRules;
use App\Support\ActedBy;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\EventChangeRequests\EventChangeRequestAsk;
use App\Support\Events\CalendarFilter;
use App\Support\Events\MeetingArea;
use App\Support\Events\MeetingAreaInput;
use App\Support\Events\MeetingInput;
use App\Support\Refusal;
use Carbon\CarbonImmutable;

/**
 * The chapter of requests to move or cancel a class (docs/design.md EVT-11), made at the real now through
 * the class change requests part, as an instructor would ask on the portal: the sample member who teaches
 * the class after next ({@see InstructorSamples}) asks for a class they teach, one not started where there
 * is one, to have its meetings to come moved a week on: they ask once and withdraw it, ask again and the
 * sample admin declines it, since the room is taken that evening, and ask a third time, so the class shows
 * each way a request ends and the events role's list of requests from instructors holds one waiting. A meeting that has started keeps its time, so a class under way is asked
 * of as well. Only the set's own classes that somebody is signed up for are asked of: for any other the
 * move would be made at once and nothing would wait. Where a class of theirs has a request waiting
 * already, or none has anybody signed up, nothing more is asked, so a second load on the same day adds
 * nothing.
 */
final readonly class EventChangeRequestSamples implements SampleChapter
{
    /** The roster number of the sample member who asks, the one who teaches the class after next. */
    private const int ASKER = 2;

    /** How many days ahead the classes are looked for, as far as the instructors' chapter looks. */
    private const int DAYS_AHEAD = 60;

    /** Why they ask. */
    private const string REASON = 'I am away at a conference that week. The same evening a week later suits me.';

    /** Why the sample admin declines the second request. */
    private const string DECLINE_REASON = 'The classroom is booked for a private event that evening. Ask again once it is free.';

    /**
     * @param  EventChangeRequests  $requests  Makes the request.
     * @param  EventChangeRequestReader  $reader  The requests there already.
     * @param  EventLists  $lists  The calendar, for the classes.
     * @param  EventInstructors  $instructors  Which classes the person teaches now.
     * @param  EventRepository  $repository  Each class's meetings.
     * @param  EventRules  $rules  Whether a class's course states how long a meeting is.
     * @param  ClassSignUps  $signUps  Which classes somebody is signed up for.
     * @param  EventDays  $days  The moment now.
     */
    public function __construct(
        private EventChangeRequests $requests,
        private EventChangeRequestReader $reader,
        private EventLists $lists,
        private EventInstructors $instructors,
        private EventRepository $repository,
        private EventRules $rules,
        private ClassSignUps $signUps,
        private EventDays $days,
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
     * Ask for a class the sample instructor teaches that somebody is signed up for, one not started where
     * there is one, to be moved a week on, where no class of theirs has one waiting.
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
        $found = InstructorSamples::ownOf($context, array_values(array_filter(AreaSamples::every(fn (PageRequest $page): Page|Refusal => $this->lists->calendar($filter, true, $page)), static fn (Event $event): bool => $event->canceled_at === null)), $this->rules);
        $taught = $this->instructors->taughtBy($person, $found);
        if ($taught === [] || $this->reader->pendingOf($taught) !== []) {
            return 0;
        }
        $meetings = $this->repository->meetingsOf($found);
        $signedUp = $this->signUps->signedUpAt($taught);
        $classes = array_values(array_filter($found, static fn (Event $event): bool => in_array($event->id, $signedUp, true) && ($meetings[$event->id] ?? []) !== []));
        // One not started yet is asked of first; one under way after it, its meetings to come alone moved.
        usort($classes, static fn (Event $one, Event $other): int => [$meetings[$one->id][0]->starts_at->toDateTimeImmutable() <= $context->now, $one->id] <=> [$meetings[$other->id][0]->starts_at->toDateTimeImmutable() <= $context->now, $other->id]);
        $now = CarbonImmutable::instance($this->days->now());
        foreach ($classes as $event) {
            // A meeting that has started keeps its start and end, since it may hold attendance and a start
            // moved a week on may still be past; the meetings to come are moved a week on. Where the
            // course states how long a meeting is, the end of one moved is left out, as an instructor's is.
            $ends = $this->rules->one($event)->lengthSeconds === null;
            $toCome = array_filter($meetings[$event->id], static fn (EventMeeting $meeting): bool => $meeting->starts_at > $now);
            if ($toCome === []) {
                continue;
            }
            // Each meeting keeps its areas, a part moved a week on with its meeting (EVT-25).
            $areas = $this->repository->meetingAreasOf([$event]);
            $ids = [];
            foreach (array_merge([], ...array_values($areas)) as $area) {
                $ids[$area->areaKey] ??= (new Area)->newQuery()->whereKey($area->areaKey)->value('public_id');
            }
            $named = static fn (EventMeeting $meeting, int $days): array => array_map(static fn (MeetingArea $area): MeetingAreaInput => new MeetingAreaInput(
                (string) $ids[$area->areaKey],
                $area->startsAt?->modify("+{$days} days"),
                $area->endsAt?->modify("+{$days} days"),
            ), $areas[$meeting->id] ?? []);
            $moved = array_map(static fn (EventMeeting $meeting): MeetingInput => $meeting->starts_at > $now
                ? new MeetingInput($meeting->public_id, $meeting->starts_at->addDays(7)->toDateTimeImmutable(), $ends ? $meeting->ends_at->addDays(7)->toDateTimeImmutable() : null, $named($meeting, 7))
                : new MeetingInput($meeting->public_id, $meeting->starts_at->toDateTimeImmutable(), $meeting->ends_at->toDateTimeImmutable(), $named($meeting, 0)), $meetings[$event->id]);
            // One refused, as a class whose time cannot be asked, is passed over for the next.
            $ask = new EventChangeRequestAsk(EventChangeRequestType::Move, self::REASON, $moved);
            $first = $this->requests->request($event, $person, $ask);
            if (! $first instanceof EventChangeRequest) {
                continue;
            }
            $this->requests->withdraw($first, $person);
            $second = $this->requests->request($event, $person, $ask);
            if ($second instanceof EventChangeRequest) {
                $this->requests->decline($second, ActedBy::person($context->admin()), self::DECLINE_REASON);
            }

            return 1 + ($second instanceof EventChangeRequest ? 1 : 0) + ($this->requests->request($event, $person, $ask) instanceof EventChangeRequest ? 1 : 0);
        }

        return 0;
    }
}
