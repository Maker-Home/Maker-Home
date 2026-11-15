<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\EventGround\CourseBook;
use App\Enums\Events\EventAudience;
use App\Models\Events\Event;
use App\Models\Events\EventAgeLine;
use App\Models\Events\EventCategoryLink;
use App\Support\EventGround\AgeLines;
use App\Support\EventGround\WhoCanCome;
use App\Support\Events\EventRuleSet;

/**
 * The one place an event's title, text, categories, who can come and the waiver are read (docs/design.md
 * EVT-1, R570, P6): a general event's from its own record, its categories and its age lines, and a class's
 * from its course at this moment, so that a change to the course holds for every class of it at once. Every
 * answer, every list's filter and every check at registering reads them here. It writes nothing.
 */
final readonly class EventRules
{
    /**
     * @param  CourseBook  $courses  A class's course.
     */
    public function __construct(private CourseBook $courses) {}

    /**
     * What each event is and who can come.
     *
     * @param  list<Event>  $events  The events.
     * @return array<int, EventRuleSet> By the events' row keys, every event given among them.
     */
    public function of(array $events): array
    {
        if ($events === []) {
            return [];
        }
        $general = array_values(array_filter($events, static fn (Event $event): bool => $event->course_id === null));
        $courses = $this->courses->byKeys(array_values(array_unique(array_filter(array_map(static fn (Event $event): ?int => $event->course_id, $events), static fn (?int $key): bool => $key !== null))));
        $categories = self::categoryKeysOf($general);
        $lines = self::ageLinesOf($general);
        $rules = [];
        foreach ($events as $event) {
            if ($event->course_id === null) {
                $rules[$event->id] = new EventRuleSet(
                    (string) $event->title,
                    (string) $event->description,
                    $categories[$event->id] ?? [],
                    new WhoCanCome($event->audience ?? EventAudience::Everyone, $lines[$event->id] ?? new AgeLines([])),
                    (bool) $event->waiver_asked,
                    null,
                );

                continue;
            }
            $course = $courses[$event->course_id] ?? throw new \LogicException('A class names a course that is not on record.');
            $rules[$event->id] = new EventRuleSet($course->name, $course->description, $course->categoryKeys, $course->whoCanCome, $course->waiverAsked, $course);
        }

        return $rules;
    }

    /**
     * What one event is and who can come.
     *
     * @param  Event  $event  The event.
     */
    public function one(Event $event): EventRuleSet
    {
        return $this->of([$event])[$event->id];
    }

    /**
     * The row keys of the categories of some general events, in the order they were named.
     *
     * @param  list<Event>  $events  The events.
     * @return array<int, list<int>> By the events' row keys.
     */
    private static function categoryKeysOf(array $events): array
    {
        $keys = [];
        if ($events === []) {
            return $keys;
        }
        foreach (EventCategoryLink::query()->whereIn('event_id', array_map(static fn (Event $event): int => $event->id, $events))->orderBy('id')->get() as $link) {
            $keys[$link->event_id][] = $link->event_category_id;
        }

        return $keys;
    }

    /**
     * The age lines of some general events.
     *
     * @param  list<Event>  $events  The events.
     * @return array<int, AgeLines> By the events' row keys.
     */
    private static function ageLinesOf(array $events): array
    {
        if ($events === []) {
            return [];
        }
        $lines = [];
        foreach ($events as $event) {
            $lines[$event->id] = [];
        }
        foreach (EventAgeLine::query()->whereIn('event_id', array_keys($lines))->orderBy('from_age')->get() as $row) {
            $lines[$row->event_id][$row->from_age] = $row->line;
        }

        return array_map(static fn (array $byAge): AgeLines => new AgeLines($byAge), $lines);
    }
}
