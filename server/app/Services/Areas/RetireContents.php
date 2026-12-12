<?php

declare(strict_types=1);

namespace App\Services\Areas;

use App\Enums\EventGround\AgeLine;
use App\Models\Areas\Area;
use App\Models\Areas\AreaAgeLine;
use App\Models\Certifications\Certification;
use App\Models\Courses\Course;
use App\Models\Courses\CourseAccessArea;
use App\Models\Events\Event;
use App\Models\Events\EventAccessArea;
use App\Models\Events\EventMeeting;
use App\Models\Hardware\Hardware;
use App\Models\Tools\Tool;
use App\Services\Access\AgeLineTables;
use App\Services\EventGround\AgeLineCheck;
use App\Services\Permissions\RoleService;
use App\Support\Areas\AreaRetirement;
use App\Support\EventGround\AgeLines;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Psr\Clock\ClockInterface;

/**
 * What retiring an area moves (docs/design.md ACC-29, EVT-25, EVT-34, EVT-39, CERT-1, AGE-4), read in a fixed
 * number of statements however much there is: the areas directly inside it, its tools and the hardware
 * located at it, each not retired; every coming event held in it, drafts and private ones included; every
 * coming event and every course not retired whose access opens it, and those of them that keep its door
 * unlocked; every certification not retired that belongs to it; and, for an area that takes it, the lines of
 * the age bands where the retired area's is stricter.
 * An event is coming where it is not canceled and has a meeting not yet ended, as the list of people reads a
 * coming registration (ADM-1), so a series under way is coming and a past or canceled one is left where it
 * was.
 *
 * Read for retiring, each record is taken for update as it is listed, in this order: the areas, the tools,
 * the hardware, the events lower key first in one statement, the courses lower key first, and, where any
 * certification is to move, the lock every change of a role or a certification takes, then the
 * certifications lower key first: the order changing a certification takes the two in. The area retired
 * and the area that takes it are the caller's to lock first.
 */
final readonly class RetireContents
{
    /**
     * @param  ClockInterface  $clock  The moment a meeting is measured against.
     * @param  AgeLineCheck  $bands  The age bands as they are set now.
     * @param  AgeLineTables  $ageLineTables  Whether the age lines' tables are there yet.
     * @param  RoleService  $roles  The lock a change of a certification takes before its row.
     */
    public function __construct(
        private ClockInterface $clock,
        private AgeLineCheck $bands,
        private AgeLineTables $ageLineTables,
        private RoleService $roles,
    ) {}

    /**
     * What retiring the area moves, each record taken for update as it is listed.
     *
     * @param  Area  $area  The area retired, locked.
     * @param  ?Area  $moveTo  The area that takes it, locked; null where none was named, when no age line is read.
     */
    public function forRetiring(Area $area, ?Area $moveTo): AreaRetirement
    {
        return $this->read($area, true, $moveTo === null ? null : $this->linesFor($area, $moveTo));
    }

    /**
     * What retiring the area would move, read with nothing locked, and its own lines stricter than alone
     * in place of the lines an area that takes it would be given, since none is named yet.
     *
     * @param  Area  $area  The area.
     */
    public function preview(Area $area): AreaRetirement
    {
        if ($area->retired_at !== null) {
            return new AreaRetirement([], [], [], [], [], [], [], null, [], []);
        }
        $own = $this->ownLines($area);
        $strict = [];
        foreach ($this->bands->forEveryBand(new AgeLines($own)) as ['band' => $band, 'line' => $line]) {
            if ($line !== AgeLine::Alone) {
                $strict[] = ['fromAge' => $band->from, 'line' => $line];
            }
        }

        return $this->read($area, false, $strict === [] ? null : $strict);
    }

    /**
     * When each coming event's next meeting not yet ended starts, read in one statement.
     *
     * @param  list<Event>  $events  The events.
     * @return array<int, CarbonImmutable> By the events' row keys.
     */
    public function nextMeetingStarts(array $events): array
    {
        if ($events === []) {
            return [];
        }
        $starts = [];
        $rows = EventMeeting::query()->whereIn('event_id', array_map(static fn (Event $event): int => $event->id, $events))
            ->where('ends_at', '>', $this->now())
            ->groupBy('event_id')->toBase()->selectRaw('event_id, min(starts_at) as starts_at')->get()->all();
        foreach ($rows as $row) {
            /** @var object{event_id: int|string, starts_at: string} $row */
            $starts[(int) $row->event_id] = CarbonImmutable::parse($row->starts_at)->utc();
        }

        return $starts;
    }

    /**
     * Everything that moves, read in order, each taken for update where asked.
     *
     * @param  Area  $area  The area retired.
     * @param  bool  $forUpdate  Whether each record is taken for update.
     * @param  ?list<array{fromAge: int, line: AgeLine}>  $ageLines  The age lines, worked out already.
     */
    private function read(Area $area, bool $forUpdate, ?array $ageLines): AreaRetirement
    {
        $locked = static function (Builder $query) use ($forUpdate): Builder {
            return $forUpdate ? $query->orderBy('id')->lockForUpdate() : $query->orderBy('id');
        };
        /** @var list<Area> $areas */
        $areas = array_values($locked(Area::query()->where('parent_id', $area->id)->whereNull('retired_at'))->get()->all());
        /** @var list<Tool> $tools */
        $tools = array_values($locked(Tool::query()->where('area_id', $area->id)->whereNull('retired_at'))->get()->all());
        /** @var list<Hardware> $hardware */
        $hardware = array_values($locked(Hardware::query()->where('area_id', $area->id)->whereNull('retired_at'))->get()->all());
        $now = $this->now();
        // A coming event names the area where a meeting of it not yet ended names it (EVT-25): a meeting
        // ended keeps the area it was held in (ACC-29).
        $named = static fn (QueryBuilder $held): QueryBuilder => $held->from('event_meeting_areas')
            ->join('event_meetings', 'event_meetings.id', '=', 'event_meeting_areas.event_meeting_id')
            ->whereColumn('event_meetings.event_id', 'events.id')
            ->where('event_meetings.ends_at', '>', $now)
            ->where('event_meeting_areas.area_id', $area->id);
        // The events held in it and those whose access opens it are taken in one statement, lower key first.
        /** @var list<Event> $events */
        $events = array_values($locked(Event::query()->whereNull('canceled_at')
            ->whereExists(static fn (QueryBuilder $meetings): QueryBuilder => $meetings->from('event_meetings')->whereColumn('event_meetings.event_id', 'events.id')->where('event_meetings.ends_at', '>', $now))
            ->where(static fn (Builder $either): Builder => $either->whereExists($named)
                ->orWhereExists(static fn (QueryBuilder $opens): QueryBuilder => $opens->from('event_access_areas')->whereColumn('event_access_areas.event_id', 'events.id')->where('event_access_areas.area_id', $area->id))))->get()->all());
        $holding = $events === [] ? [] : array_map(static fn (mixed $key): int => (int) $key, Event::query()->whereKey(array_map(static fn (Event $event): int => $event->id, $events))->whereExists($named)->pluck('id')->all());
        $opening = [];
        $unlocking = [];
        $rows = $events === [] ? [] : EventAccessArea::query()->where('area_id', $area->id)->whereIn('event_id', array_map(static fn (Event $event): int => $event->id, $events))->get(['event_id', 'unlock_seconds'])->all();
        foreach ($rows as $row) {
            $opening[] = $row->event_id;
            if ($row->unlock_seconds !== null) {
                $unlocking[] = $row->event_id;
            }
        }
        /** @var list<Course> $courses */
        $courses = array_values($locked(Course::query()->whereNull('retired_at')
            ->whereExists(static fn (QueryBuilder $opens): QueryBuilder => $opens->from('course_access_areas')->whereColumn('course_access_areas.course_id', 'courses.id')->where('course_access_areas.area_id', $area->id)))->get()->all());
        $courseUnlocking = $courses === [] ? [] : CourseAccessArea::query()->where('area_id', $area->id)->whereNotNull('unlock_seconds')
            ->whereIn('course_id', array_map(static fn (Course $course): int => $course->id, $courses))->pluck('course_id')->all();
        $certifications = Certification::query()->whereNull('retired_at')->where('area_id', $area->id);
        if ($forUpdate && (clone $certifications)->exists()) {
            $this->roles->lock();
        }
        /** @var list<Certification> $managed */
        $managed = array_values($locked($certifications)->get()->all());

        return new AreaRetirement(
            $areas,
            $tools,
            $hardware,
            array_values(array_filter($events, static fn (Event $event): bool => in_array($event->id, $holding, true))),
            array_values(array_filter($events, static fn (Event $event): bool => in_array($event->id, $opening, true))),
            $courses,
            $managed,
            $ageLines,
            array_values(array_filter($events, static fn (Event $event): bool => in_array($event->id, $unlocking, true))),
            array_values(array_filter($courses, static fn (Course $course): bool => in_array($course->id, $courseUnlocking, true))),
        );
    }

    /**
     * The lines the area that takes it is given, whole: for each band, the stricter of its own line and the
     * retired area's, a band where neither has a row left out; null where no band of the retired area's is
     * stricter, so nothing is written.
     *
     * @param  Area  $retired  The area retired.
     * @param  Area  $taker  The area that takes it.
     * @return ?list<array{fromAge: int, line: AgeLine}>
     */
    private function linesFor(Area $retired, Area $taker): ?array
    {
        if (! $this->ageLineTables->isThere()) {
            return null;
        }
        $rows = AreaAgeLine::query()->whereIn('area_id', [$retired->id, $taker->id])->get()->all();
        $theirs = [];
        $own = [];
        foreach ($rows as $row) {
            if ($row->area_id === $retired->id) {
                $theirs[$row->from_age] = $row->line;
            } else {
                $own[$row->from_age] = $row->line;
            }
        }
        $retiredLines = new AgeLines($theirs);
        $stricter = false;
        $lines = [];
        foreach ($this->bands->forEveryBand(new AgeLines($own)) as ['band' => $band, 'line' => $line]) {
            $other = $retiredLines->lineFor($band->from);
            if ($other->isStricterThan($line)) {
                $stricter = true;
                $line = $other;
            }
            if ($line !== AgeLine::Alone || isset($own[$band->from])) {
                $lines[] = ['fromAge' => $band->from, 'line' => $line];
            }
        }

        return $stricter ? $lines : null;
    }

    /**
     * An area's own lines, by the age each band starts at; none before the tables are there.
     *
     * @param  Area  $area  The area.
     * @return array<int, AgeLine>
     */
    private function ownLines(Area $area): array
    {
        if (! $this->ageLineTables->isThere()) {
            return [];
        }
        $own = [];
        foreach (AreaAgeLine::query()->where('area_id', $area->id)->get()->all() as $row) {
            $own[$row->from_age] = $row->line;
        }

        return $own;
    }

    /**
     * The moment now, in UTC, as the database compares it.
     */
    private function now(): string
    {
        return CarbonImmutable::instance($this->clock->now())->utc()->format('Y-m-d H:i:s.uP');
    }
}
