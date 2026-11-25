<?php

declare(strict_types=1);

namespace App\Http\Requests\Calendar;

use App\Enums\Events\EventAudience;
use App\Enums\Events\EventRegistration;
use App\Enums\Events\EventState;
use App\Enums\Events\EventType;
use App\Http\Requests\DayRangeFields;
use App\Http\Requests\Events\EventFields;
use App\Services\Events\EventAudiences;
use App\Services\Lists\DayRanges;
use App\Support\Api\Caller;
use App\Support\Contract\QueryBoolean;
use App\Support\Events\CalendarFilter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The fields that say which events the list of events keeps (docs/design.md EVT-2, EVT-28, EVT-29, ADM-1,
 * API-5): a span of days, open on a side left out, or a preset of days, words to search for in the name,
 * and the filters, each optional, as the list and an event's place in it both read them.
 */
trait EventListFields
{
    use DayRangeFields;
    use SpanOfDays;

    /**
     * The rules of the span, then the filters.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        $state = '(?:'.implode('|', array_map(static fn (EventState $state): string => $state->value, EventState::cases())).')';

        return [
            // The span first, as every client has sent it from the start.
            ...$this->openSpanRules(),
            ...$this->presetRules(),
            'state' => ['sometimes', 'string', 'max:64', 'regex:/^'.$state.'(?:,'.$state.')*$/'],
            'audience' => ['sometimes', Rule::enum(EventAudience::class)],
            'categoryId' => ['sometimes', 'string', EventFields::ID_PATTERN],
            'type' => ['sometimes', Rule::enum(EventType::class)],
            'courseId' => ['sometimes', 'string', EventFields::ID_PATTERN],
            'areaId' => ['sometimes', 'string', EventFields::ID_PATTERN],
            'instructorId' => ['sometimes', 'string', EventFields::ID_PATTERN],
            'firstOfRunId' => ['sometimes', 'string', EventFields::ID_PATTERN],
            'free' => ['sometimes', new QueryBoolean],
            'registration' => ['sometimes', Rule::enum(EventRegistration::class)],
            'coming' => ['sometimes', new QueryBoolean],
            'mine' => ['sometimes', new QueryBoolean],
            'needsTeacher' => ['sometimes', new QueryBoolean],
            'search' => ['sometimes', 'string', 'min:2', 'max:100'],
        ];
    }

    /**
     * The checks the rules cannot state: the span's ({@see SpanOfDays}), and a preset is not sent beside a
     * day and covers no more days than the span may. A caller who reads every event is not held to the
     * span's most days: the page's own limit and its cursor bound what one call reads (ADM-1). The most days
     * hold the calendar's other callers.
     *
     * @param  EventAudiences  $audiences  Whether the caller reads every event, asked only of a longer span.
     * @param  DayRanges  $ranges  Resolves a preset, to count its days.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(EventAudiences $audiences, DayRanges $ranges): array
    {
        $unbounded = fn (): bool => $audiences->readsEveryEvent(Caller::of($this));

        // A span sent may end MOST_DAYS after its first day, so it covers one day more, both ends counted.
        return [...$this->presetCheck($ranges, self::MOST_DAYS + 1, $unbounded), ...$this->spanChecks($unbounded)];
    }

    /**
     * The events asked for, a preset's days resolved now.
     *
     * @param  DayRanges  $ranges  Resolves a preset.
     */
    public function filter(DayRanges $ranges): CalendarFilter
    {
        [$from, $until] = $this->rangeDays($ranges);
        $states = $this->validated('state');
        $named = is_string($states) ? explode(',', $states) : [];
        $audience = $this->validated('audience');
        $text = fn (string $field): ?string => is_string($this->validated($field)) ? (string) $this->validated($field) : null;
        $type = $text('type');
        $registration = $text('registration');
        $free = $this->validated('free');
        $coming = $this->validated('coming');
        $mine = $this->validated('mine');
        $needsTeacher = $this->validated('needsTeacher');

        return new CalendarFilter(
            from: $from,
            until: $until,
            categoryId: $text('categoryId'),
            type: $type === null ? null : EventType::from($type),
            courseId: $text('courseId'),
            free: match (true) {
                $free === true || $free === 'true' => true,
                $free === false || $free === 'false' => false,
                default => null,
            },
            registration: $registration === null ? null : EventRegistration::from($registration),
            comingOnly: $coming === true || $coming === 'true',
            mine: $mine === true || $mine === 'true',
            instructorId: $text('instructorId'),
            needsTeacher: match (true) {
                $needsTeacher === true || $needsTeacher === 'true' => true,
                $needsTeacher === false || $needsTeacher === 'false' => false,
                default => null,
            },
            states: array_values(array_filter(EventState::cases(), static fn (EventState $state): bool => in_array($state->value, $named, true))),
            audience: is_string($audience) ? EventAudience::from($audience) : null,
            areaId: $text('areaId'),
            firstOfRunId: $text('firstOfRunId'),
            words: $this->words(),
        );
    }

    /**
     * The words searched for, each to be found in the event's name; none for any name.
     *
     * @return list<string>
     */
    private function words(): array
    {
        $search = $this->validated('search');
        $words = is_string($search) ? preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) : [];

        return $words === false ? [] : $words;
    }
}
