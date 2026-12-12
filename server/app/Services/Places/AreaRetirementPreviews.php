<?php

declare(strict_types=1);

namespace App\Services\Places;

use App\Http\Controllers\Api\Areas\ReadArea;
use App\Http\Controllers\Api\Certifications\ReadCertification;
use App\Http\Controllers\Api\Hardware\ReadHardware;
use App\Http\Controllers\Api\Tools\ReadTool;
use App\Http\Resources\Areas\AreaRetirementPreview;
use App\Http\Resources\Areas\ComingEventItem;
use App\Http\Resources\Areas\ComingEventsPart;
use App\Http\Resources\Areas\RetirementAgeLine;
use App\Http\Resources\Areas\RetirementItem;
use App\Http\Resources\Areas\RetirementPart;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\Hardware\Hardware;
use App\Models\Registrations\Registration;
use App\Models\Tools\Tool;
use App\Services\Areas\RetireContents;
use App\Services\Courses\CourseListVisibility;
use App\Services\Events\EventAudiences;
use App\Services\Events\EventRepository;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Courses\CourseForAudience;
use Illuminate\Database\Eloquent\Model;

/**
 * The answer of what retiring an area would move (docs/design.md ACC-29), put together from what
 * {@see RetireContents} reads, in a number of statements that does not grow with what would move: each part
 * counts every record, and names, by its read's own permission, those the caller may read. An event is read
 * by a caller who reads every event, and a published event that is not private by anyone, as reading one
 * answers it. It counts the people registered for the published events that would move, each of whom is
 * sent the notice of a move, and names none of them.
 */
final readonly class AreaRetirementPreviews
{
    /**
     * @param  RetireContents  $contents  What retiring it would move.
     * @param  ReadPermission  $reads  Whether the caller may read each record, as its read declares.
     * @param  EventAudiences  $audiences  Whether the caller reads every event.
     * @param  EventRepository  $events  The title of each event.
     * @param  CourseListVisibility  $courses  Whether the caller reads each course, as reading one answers it.
     */
    public function __construct(
        private RetireContents $contents,
        private ReadPermission $reads,
        private EventAudiences $audiences,
        private EventRepository $events,
        private CourseListVisibility $courses,
    ) {}

    /**
     * The preview of an area.
     *
     * @param  Area  $area  The area.
     * @param  Caller  $caller  Who is asking.
     */
    public function of(Area $area, Caller $caller): AreaRetirementPreview
    {
        $moves = $this->contents->preview($area);
        $everyEvent = ($moves->comingEvents !== [] || $moves->eventAccess !== []) && $this->audiences->readsEveryEvent($caller);
        $readable = static fn (Event $event): bool => $everyEvent || ($event->published_at !== null && ! $event->private);
        $titles = [];
        foreach ($this->events->rulesOfEach(array_values(array_filter([...$moves->comingEvents, ...$moves->eventAccess], $readable))) as $key => $rules) {
            $titles[$key] = $rules->title;
        }
        $starts = $this->contents->nextMeetingStarts(array_values(array_filter($moves->comingEvents, $readable)));
        $coming = [];
        foreach (array_filter($moves->comingEvents, $readable) as $event) {
            $coming[] = new ComingEventItem($event->publicId(), $titles[$event->id] ?? '', ($starts[$event->id] ?? throw new \LogicException('A coming event has a meeting not yet ended.'))->toDateTimeImmutable());
        }
        usort($coming, static fn (ComingEventItem $one, ComingEventItem $other): int => [$one->nextMeetingStart, $one->id->value] <=> [$other->nextMeetingStart, $other->id->value]);
        $eventAccess = array_map(static fn (Event $event): RetirementItem => new RetirementItem($event->publicId(), $titles[$event->id] ?? ''), array_values(array_filter($moves->eventAccess, $readable)));
        $eventUnlocks = array_map(static fn (Event $event): RetirementItem => new RetirementItem($event->publicId(), $titles[$event->id] ?? ''), array_values(array_filter($moves->eventUnlocks, $readable)));
        $published = array_values(array_filter($moves->comingEvents, static fn (Event $event): bool => $event->published_at !== null));

        return new AreaRetirementPreview(
            $moves->needsMoveTo(),
            $this->part($caller, ReadArea::class, $moves->areas, static fn (Area $one): RetirementItem => new RetirementItem($one->publicId(), $one->name)),
            $this->part($caller, ReadTool::class, $moves->tools, static fn (Tool $one): RetirementItem => new RetirementItem($one->publicId(), $one->name)),
            $this->part($caller, ReadHardware::class, $moves->hardware, static fn (Hardware $one): RetirementItem => new RetirementItem($one->publicId(), $one->name)),
            new ComingEventsPart(count($moves->comingEvents), $coming),
            new RetirementPart(count($moves->eventAccess), self::byName($eventAccess)),
            $this->coursePart($caller, $moves->courseAccess),
            $this->part($caller, ReadCertification::class, $moves->certifications, static fn (Certification $one): RetirementItem => new RetirementItem($one->publicId(), $one->name)),
            array_map(static fn (array $line): RetirementAgeLine => new RetirementAgeLine($line['fromAge'], $line['line']), $moves->ageLines ?? []),
            new RetirementPart(count($moves->eventUnlocks), self::byName($eventUnlocks)),
            $this->coursePart($caller, $moves->courseUnlocks),
            count($published),
            self::peopleRegistered($published),
        );
    }

    /**
     * How many people hold a registration not canceled for some events, each counted once, read in one
     * statement: those a move of the events is sent to.
     *
     * @param  list<Event>  $events  The events.
     */
    private static function peopleRegistered(array $events): int
    {
        if ($events === []) {
            return 0;
        }

        return Registration::query()->whereIn('event_id', array_map(static fn (Event $event): int => $event->id, $events))
            ->whereNull('canceled_at')->distinct()->count('person_id');
    }

    /**
     * One part: how many, and by name those the caller may read as the record's read declares it.
     *
     * @template TRecord of Model
     *
     * @param  Caller  $caller  Who is asking.
     * @param  class-string  $read  The controller of the record's read.
     * @param  list<TRecord>  $records  The records that would move.
     * @param  \Closure(TRecord): RetirementItem  $item  Each record named.
     */
    private function part(Caller $caller, string $read, array $records, \Closure $item): RetirementPart
    {
        $items = [];
        foreach ($records as $record) {
            if ($this->reads->isGrantedFor($caller, $read, $record)) {
                $items[] = $item($record);
            }
        }

        return new RetirementPart(count($records), self::byName($items));
    }

    /**
     * One part of courses: how many, and by name those the caller reads as reading one answers it, a course
     * for everyone by anyone, which the read of a course decides in its own code ({@see CourseListVisibility::readsCourse()}).
     *
     * @param  Caller  $caller  Who is asking.
     * @param  list<Course>  $courses  The courses that would move.
     */
    private function coursePart(Caller $caller, array $courses): RetirementPart
    {
        $items = [];
        foreach ($courses as $course) {
            if ($this->courses->readsCourse($caller, $course->retired_at === null ? new CourseForAudience($course) : $course) === true) {
                $items[] = new RetirementItem($course->publicId(), $course->name);
            }
        }

        return new RetirementPart(count($courses), self::byName($items));
    }

    /**
     * Records in the order of their names, then their ids.
     *
     * @param  list<RetirementItem>  $items  The records.
     * @return list<RetirementItem>
     */
    private static function byName(array $items): array
    {
        usort($items, static fn (RetirementItem $one, RetirementItem $other): int => [mb_strtolower($one->name), $one->id->value] <=> [mb_strtolower($other->name), $other->id->value]);

        return $items;
    }
}
