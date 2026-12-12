<?php

declare(strict_types=1);

namespace App\Services\Areas;

use App\Enums\Events\EventPlaceType;
use App\Enums\Events\EventRange;
use App\Models\Areas\Area;
use App\Models\Events\EventMeeting;
use App\Services\Access\PlaceAgeLines;
use App\Services\Certifications\Certifications;
use App\Services\Courses\Courses;
use App\Services\Events\EventDays;
use App\Services\Events\EventRanges;
use App\Services\Events\EventRepository;
use App\Support\ActedBy;
use App\Support\Areas\AreaRetirement;
use App\Support\Certifications\CertificationChange;
use App\Support\Courses\CourseChange;
use App\Support\Events\EventAccess;
use App\Support\Events\EventPlaceInput;
use App\Support\Events\EventSchedule;
use App\Support\Events\MeetingArea;
use App\Support\Events\MeetingAreaInput;
use App\Support\Events\MeetingInput;
use App\Support\Refusal;

/**
 * The moves of retiring an area that are other parts' records (docs/design.md ACC-29, EVT-25, EVT-34,
 * EVT-39, CERT-1, AGE-4), each through the code that moves one by hand, so each is audited, announced and
 * told as that move is: every coming event held in the area retired is held in the area that takes it, its
 * meetings kept whole, each row of a meeting not yet ended that names the area retired naming the area that
 * takes it, parts kept, and a meeting ended keeping the area it was held in, as giving an event its meetings
 * and place moves it, one move for each event, a published one with the reason that
 * says why; every coming event and every course whose access opens it opens that area in its place, once,
 * the retired area's door kept unlocked turned off, nothing else of the access changed;
 * every certification that belongs to it belongs to that area; and that area is given its stricter age
 * lines whole. {@see Areas::retire()} calls it inside its transaction, after the areas, tools and hardware
 * inside have moved. It is apart from the areas part's own class since the events, the courses and the
 * certifications ask the permission function, which reads the areas.
 */
final readonly class RetireUseMoves
{
    /**
     * @param  EventRanges  $ranges  Moves a coming event, as a move of its place by hand moves it.
     * @param  EventRepository  $events  The meetings of an event moved, and the access of an event.
     * @param  Courses  $courses  The access of a course.
     * @param  Certifications  $certifications  Moves a certification.
     * @param  PlaceAgeLines  $ageLines  Sets the lines of the area that takes it.
     * @param  EventDays  $days  The moment now, which tells a meeting ended from one to come.
     */
    public function __construct(
        private EventRanges $ranges,
        private EventRepository $events,
        private Courses $courses,
        private Certifications $certifications,
        private PlaceAgeLines $ageLines,
        private EventDays $days,
    ) {}

    /**
     * The moves, as {@see Areas::retire()} asks them.
     *
     * @param  bool  $allowDoubleBooking  Whether an event moved is saved although the area that takes it is held then.
     * @param  ?ActedBy  $by  Who retires it, as a change of a certification asks; null for the system.
     * @return \Closure(Area, Area, AreaRetirement): ?Refusal Given the area retired, the area that takes it and
     *                                                        what moves, each locked; the first refusal of any
     *                                                        move, or null where all moved.
     */
    public function moves(bool $allowDoubleBooking, ?ActedBy $by): \Closure
    {
        return fn (Area $retired, Area $moveTo, AreaRetirement $contents): ?Refusal => $this->move($retired, $moveTo, $contents, $allowDoubleBooking, $by);
    }

    /**
     * Move each, stopping at the first refusal.
     *
     * @param  Area  $retired  The area retired, locked.
     * @param  Area  $moveTo  The area that takes it, locked.
     * @param  AreaRetirement  $contents  What moves, each locked.
     * @param  bool  $allowDoubleBooking  Whether an event moved is saved although the area is held then.
     * @param  ?ActedBy  $by  Who retires it; null for the system.
     */
    private function move(Area $retired, Area $moveTo, AreaRetirement $contents, bool $allowDoubleBooking, ?ActedBy $by): ?Refusal
    {
        $meetings = $this->events->meetingsOf($contents->comingEvents);
        $meetingAreas = $this->events->meetingAreasOf($contents->comingEvents);
        $keys = [];
        foreach ($meetingAreas as $named) {
            foreach ($named as $area) {
                $keys[$area->areaKey] = $area->areaKey;
            }
        }
        /** @var array<int, string> $ids */
        $ids = $keys === [] ? [] : Area::query()->whereKey(array_values($keys))->pluck('public_id', 'id')->all();
        $now = $this->days->now();
        $place = new EventPlaceInput(EventPlaceType::Area);
        $reason = "Held in {$moveTo->name} now: {$retired->name} was retired.";
        foreach ($contents->comingEvents as $event) {
            $kept = array_map(static function (EventMeeting $meeting) use ($meetingAreas, $ids, $retired, $moveTo, $now): MeetingInput {
                $ended = $meeting->ends_at <= $now;
                $areas = array_map(static fn (MeetingArea $area): MeetingAreaInput => new MeetingAreaInput(
                    $area->areaKey === $retired->id && ! $ended ? $moveTo->public_id : $ids[$area->areaKey],
                    $area->startsAt,
                    $area->endsAt,
                ), $meetingAreas[$meeting->id] ?? []);

                return new MeetingInput($meeting->public_id, $meeting->starts_at->toDateTimeImmutable(), $meeting->ends_at->toDateTimeImmutable(), $areas);
            }, $meetings[$event->id] ?? []);
            $moved = $this->ranges->schedule($event, EventRange::ThisEvent, new EventSchedule($kept, $place, $reason), $allowDoubleBooking);
            if ($moved instanceof Refusal) {
                return $moved;
            }
        }
        $eventAccess = $this->events->accessOf($contents->eventAccess);
        foreach ($contents->eventAccess as $event) {
            $set = $this->events->setAccess($event, self::accessMoved($eventAccess[$event->id], $retired->id, $moveTo->id));
            if ($set instanceof Refusal) {
                return $set;
            }
        }
        $courseAccess = $this->courses->accessOf($contents->courseAccess);
        foreach ($contents->courseAccess as $course) {
            $none = new CourseChange(null, null, null, false, null, false, null, null);
            $changed = $this->courses->change($course, $none, self::accessMoved($courseAccess[$course->id], $retired->id, $moveTo->id));
            if ($changed instanceof Refusal) {
                return $changed;
            }
        }
        foreach ($contents->certifications as $certification) {
            $changed = $this->certifications->change($certification, new CertificationChange(changesArea: true, area: $moveTo), $by);
            if ($changed instanceof Refusal) {
                return $changed;
            }
        }
        $lines = $contents->ageLines === null ? null : $this->ageLines->setForArea($moveTo, $contents->ageLines);

        return $lines instanceof Refusal ? $lines : null;
    }

    /**
     * An access that opens the area retired, opening the area that takes it in its place, once where it
     * opened both. The retired area's door kept unlocked is turned off, and nothing of it is carried to
     * the area that takes it, whose own time stays where the access named one (EVT-39): an admin or the
     * instructor turns it on again by an edit. Nothing else of it changes.
     *
     * @param  EventAccess  $access  The access as it stands.
     * @param  int  $retiredKey  The row key of the area retired.
     * @param  int  $moveToKey  The row key of the area that takes it.
     */
    private static function accessMoved(EventAccess $access, int $retiredKey, int $moveToKey): EventAccess
    {
        $areas = [];
        foreach ($access->areaKeys as $key) {
            $key = $key === $retiredKey ? $moveToKey : $key;
            if (! in_array($key, $areas, true)) {
                $areas[] = $key;
            }
        }
        $unlocks = $access->unlockSeconds;
        unset($unlocks[$retiredKey]);

        return new EventAccess($areas, $access->tools, $access->startsBeforeSeconds, $access->endsAfterSeconds, $access->instructorFirstAtOutsideDoors, $unlocks, $access->toolUnlockSeconds);
    }
}
