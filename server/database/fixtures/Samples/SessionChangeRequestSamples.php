<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Enums\SessionChangeRequests\SessionChangeRequestType;
use App\Enums\Sessions\ProgramType;
use App\Models\Areas\Area;
use App\Models\SessionChangeRequests\SessionChangeRequest;
use App\Models\Sessions\Session;
use App\Services\SessionChangeRequests\SessionChangeRequestReader;
use App\Services\SessionChangeRequests\SessionChangeRequests;
use App\Services\SessionChangeRequests\SessionSignUps;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionInstructors;
use App\Services\Sessions\SessionLists;
use App\Services\Sessions\SessionRepository;
use App\Services\Sessions\SessionRules;
use App\Support\ActedBy;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use App\Support\SessionChangeRequests\SessionChangeRequestAsk;
use App\Support\Sessions\BookedArea;
use App\Support\Sessions\BookedAreaInput;
use App\Support\Sessions\CalendarFilter;
use App\Support\Sessions\SessionTimesInput;
use Carbon\CarbonImmutable;

/**
 * The chapter of requests to move or cancel a class (docs/design.md EVT-11), made at the real now through
 * the class change requests part, as an instructor would ask on the portal: the sample member who teaches
 * the class after next ({@see InstructorSamples}) asks for a class they teach, one not started, to be moved
 * a week on: they ask once and withdraw it, ask again and the
 * sample admin declines it, since the room is taken that evening, and ask a third time, so the class shows
 * each way a request ends and the events role's list of requests from instructors holds one waiting. Only the set's own classes that somebody is signed up for are asked of: for any other the
 * move would be made at once and nothing would wait. Where a class of theirs has a request waiting
 * already, or none has anybody signed up, nothing more is asked, so a second load on the same day adds
 * nothing.
 */
final readonly class SessionChangeRequestSamples implements SampleChapter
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
     * @param  SessionChangeRequests  $requests  Makes the request.
     * @param  SessionChangeRequestReader  $reader  The requests there already.
     * @param  SessionLists  $lists  The calendar, for the classes.
     * @param  SessionInstructors  $instructors  Which classes the person teaches now.
     * @param  SessionRepository  $repository  The areas each class books.
     * @param  SessionRules  $rules  Whether a class's program states how long a class is.
     * @param  SessionSignUps  $signUps  Which classes somebody is signed up for.
     * @param  SessionDays  $days  The moment now.
     */
    public function __construct(
        private SessionChangeRequests $requests,
        private SessionChangeRequestReader $reader,
        private SessionLists $lists,
        private SessionInstructors $instructors,
        private SessionRepository $repository,
        private SessionRules $rules,
        private SessionSignUps $signUps,
        private SessionDays $days,
    ) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'sessionChangeRequests';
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
     * Ask for a class the sample instructor teaches that somebody is signed up for, one not started, to be
     * moved a week on, where no class of theirs has one waiting.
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
        $filter = new CalendarFilter($from, $context->dayOf($context->morningOf($from)->modify('+'.self::DAYS_AHEAD.' days')), type: ProgramType::ClassProgram, comingOnly: true);
        $found = InstructorSamples::ownOf($context, array_values(array_filter(AreaSamples::every(fn (PageRequest $page): Page|Refusal => $this->lists->calendar($filter, true, $page)), static fn (Session $session): bool => $session->canceled_at === null)), $this->rules);
        $taught = $this->instructors->taughtBy($person, $found);
        if ($taught === [] || $this->reader->pendingOf($taught) !== []) {
            return 0;
        }
        $signedUp = $this->signUps->signedUpAt($taught);
        $now = CarbonImmutable::instance($this->days->now());
        $sessions = array_values(array_filter($found, static fn (Session $session): bool => in_array($session->id, $signedUp, true) && $session->starts_at > $now));
        usort($sessions, static fn (Session $one, Session $other): int => $one->id <=> $other->id);
        foreach ($sessions as $session) {
            // Moved a week on. Where the program states how long a class is, the end is left out, as an
            // instructor's is. The class keeps its areas, a part moved a week on with it (EVT-25).
            $ends = $this->rules->one($session)->program->lengthSeconds === null;
            $areas = $this->repository->areasOf([$session])[$session->id] ?? [];
            $named = array_map(static fn (BookedArea $area): BookedAreaInput => new BookedAreaInput(
                (string) (new Area)->newQuery()->whereKey($area->areaKey)->value('public_id'),
                $area->startsAt?->modify('+7 days'),
                $area->endsAt?->modify('+7 days'),
            ), $areas);
            $moved = new SessionTimesInput($session->starts_at->addDays(7)->toDateTimeImmutable(), $ends ? $session->ends_at->addDays(7)->toDateTimeImmutable() : null, $named);
            // One refused, as a class whose time cannot be asked, is passed over for the next.
            $ask = new SessionChangeRequestAsk(SessionChangeRequestType::Move, self::REASON, $moved);
            $first = $this->requests->request($session, $person, $ask);
            if (! $first instanceof SessionChangeRequest) {
                continue;
            }
            $this->requests->withdraw($first, $person);
            $second = $this->requests->request($session, $person, $ask);
            if ($second instanceof SessionChangeRequest) {
                $this->requests->decline($second, ActedBy::person($context->admin()), self::DECLINE_REASON);
            }

            return 1 + ($second instanceof SessionChangeRequest ? 1 : 0) + ($this->requests->request($session, $person, $ask) instanceof SessionChangeRequest ? 1 : 0);
        }

        return 0;
    }
}
