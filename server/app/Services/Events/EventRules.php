<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\Events\CourseRepository;
use App\Contracts\SettingsReader;
use App\Enums\Events\EventAudience;
use App\Models\Events\Event;
use App\Models\Events\EventAgeLine;
use App\Models\Events\EventCategoryLink;
use App\Support\Api\RequestMemo;
use App\Support\Events\AgeLines;
use App\Support\Events\CourseDetails;
use App\Support\Events\EventDetails;
use App\Support\Events\EventRuleSet;
use App\Support\Events\EventTermsSettings;
use App\Support\Events\PricingLevelDetails;
use App\Support\Events\WhoCanCome;
use App\Support\System\SystemSettings;

/**
 * The one place an event's title, text, categories, who can come, whether agreements are asked, its pricing
 * levels with their prices and tax classes, the length of a meeting and its seats are read (docs/design.md
 * EVT-1, EVT-2, EVT-6, EVT-43, PAY-67, R570, P6): a general event's from its own record, its categories, its
 * age lines and its levels, and a class's from its course at this moment, so that a change to the course
 * holds for every class of it at once. A class that is over or canceled is answered from what it ran at,
 * recorded on it as its course gave it then ({@see ClassRecords}), so that it shows as it ran whatever its
 * course becomes, its pricing levels among it, copied onto it then. The prices of each level and the seats of any of them then pass the one rule of how
 * a person comes and who it is for ({@see EventDetails::pricesOf()}), which the list's `free` filter applies
 * in its query. Every answer,
 * every check at registering, every price charged and publishing read them here. It writes nothing.
 */
final readonly class EventRules
{
    /**
     * @param  CourseRepository  $courses  A class's course.
     * @param  SettingsReader  $settings  The organization's currency, for a price of zero, and until when a person changes their pricing level where an event follows the setting.
     * @param  RequestMemo  $memo  Keeps each event's rules for a request that only reads, so the answer, its checks and its prices read them once.
     * @param  PricingLevels  $levels  A general event's pricing levels.
     */
    public function __construct(private CourseRepository $courses, private SettingsReader $settings, private RequestMemo $memo, private PricingLevels $levels) {}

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
        $byKey = [];
        foreach ($events as $event) {
            // An event not yet saved, or changed and not saved, is read as it is given, and never kept.
            if (! $event->exists || $event->isDirty()) {
                return $this->read($events);
            }
            $byKey[$event->id] ??= $event;
        }

        return $this->memo->many(self::class.'::of', array_keys($byKey), fn (array $missing): array => $this->read(array_map(static fn (int $key): Event => $byKey[$key], $missing)));
    }

    /**
     * What each event is and who can come, read.
     *
     * @param  list<Event>  $events  The events.
     * @return array<int, EventRuleSet> By the events' row keys.
     */
    private function read(array $events): array
    {
        $own = array_values(array_filter($events, static fn (Event $event): bool => self::statesItsOwn($event)));
        $courses = $this->courses->getByKeys(array_values(array_unique(array_filter(array_map(static fn (Event $event): ?int => $event->course_id, $events), static fn (?int $key): bool => $key !== null))));
        $categories = self::categoryKeysOf($own);
        $lines = self::ageLinesOf($own);
        $levels = $this->levels->ofEvents(array_values(array_map(static fn (Event $event): int => $event->id, array_filter($events, static fn (Event $event): bool => ($event->course_id === null || $event->recorded_at !== null) && $event->exists))));
        $currency = $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);
        $rules = [];
        foreach ($events as $event) {
            $course = $event->course_id === null ? null : ($courses[$event->course_id] ?? throw new \LogicException('A class names a course that is not on record.'));
            // A class's levels are its course's until it records the ones it ran at ({@see ClassRecords}).
            $own = $levels[$event->id] ?? [];
            $stated = $course === null || ($event->recorded_at !== null && $own !== []) ? $own : $course->pricingLevels;
            if ($course === null || self::statesItsOwn($event)) {
                $whoCanCome = new WhoCanCome($event->audience ?? EventAudience::Everyone, $lines[$event->id] ?? new AgeLines([]));
                $rules[$event->id] = new EventRuleSet((string) $event->title, (string) $event->description, $categories[$event->id] ?? [], $whoCanCome, $course === null ? (bool) $event->agreements_asked : true, $course,
                    EventDetails::seatsFor($event->registration, $event->seat_limit, self::offeredOf($stated)), self::priced($stated, $event, $whoCanCome->audience, $currency), $event->length_seconds, $course === null ? $this->changeHours($event->pricing_level_change_allowed, $event->pricing_level_change_hours_before) : $this->changeHoursOf($course),
                    $course === null ? $event->keeps_materials_fee : $course->keepsMaterialsFee);

                continue;
            }
            $rules[$event->id] = new EventRuleSet($course->name, $course->description, $course->categoryKeys, $course->whoCanCome, true, $course,
                EventDetails::seatsFor($event->registration, $course->seats, self::offeredOf($stated)), self::priced($stated, $event, $course->whoCanCome->audience, $currency), $course->lengthSeconds, $this->changeHoursOf($course), $course->keepsMaterialsFee);
        }

        return $rules;
    }

    /**
     * Until how many hours before a class's first meeting a person changes their pricing level, as its course
     * leaves it ({@see changeHours()}).
     *
     * @param  CourseDetails  $course  The course.
     * @return ?int The hours; null where a person may not.
     */
    private function changeHoursOf(CourseDetails $course): ?int
    {
        return $this->changeHours($course->pricingLevelChangeAllowed, $course->pricingLevelChangeHoursBefore);
    }

    /**
     * Until how many hours before the first meeting a person changes their pricing level, derived and never
     * stored (EVT-44, P6): none where the record allows no change, its own hours where it states them, and
     * otherwise the organization's setting, which may allow none.
     *
     * @param  bool  $allowed  Whether the record allows a change.
     * @param  ?int  $hours  The hours it states; null for the setting.
     * @return ?int The hours; null where a person may not.
     */
    private function changeHours(bool $allowed, ?int $hours): ?int
    {
        if (! $allowed) {
            return null;
        }

        return $hours ?? EventTermsSettings::pricingLevelChangeHours($this->settings->integer(EventTermsSettings::PRICING_LEVEL_CHANGE_HOURS_BEFORE));
    }

    /**
     * The levels not retired, in order.
     *
     * @param  list<PricingLevelDetails>  $levels  The levels.
     * @return list<PricingLevelDetails>
     */
    private static function offeredOf(array $levels): array
    {
        return array_values(array_filter($levels, static fn (PricingLevelDetails $level): bool => ! $level->retired));
    }

    /**
     * Each level priced as how a person comes to the event and who it is for leave it.
     *
     * @param  list<PricingLevelDetails>  $levels  The levels as stated.
     * @param  Event  $event  The event.
     * @param  EventAudience  $audience  Who it is for.
     * @param  string  $currency  The organization's currency.
     * @return list<PricingLevelDetails>
     */
    private static function priced(array $levels, Event $event, EventAudience $audience, string $currency): array
    {
        return array_map(static function (PricingLevelDetails $level) use ($event, $audience, $currency): PricingLevelDetails {
            [$member, $nonmember, $materials] = EventDetails::pricesOf($event->registration, $event->private, $audience, $currency, $level->memberPrice, $level->nonmemberPrice, $level->materialsFee);

            return $level->withPrices($member, $nonmember, $materials);
        }, $levels);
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
     * Whether an event is read from its own row: a general event, and a class recorded when it was over.
     *
     * @param  Event  $event  The event.
     */
    private static function statesItsOwn(Event $event): bool
    {
        return $event->course_id === null || $event->recorded_at !== null;
    }

    /**
     * The row keys of the categories of some events that state their own, in the order they were named.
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
     * The age lines of some events that state their own.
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
