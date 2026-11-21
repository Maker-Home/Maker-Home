<?php

declare(strict_types=1);

namespace App\Http\Requests\Calendar;

use App\Enums\Events\EventAudience;
use App\Enums\Events\EventRegistration;
use App\Enums\Events\EventState;
use App\Enums\Events\EventType;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\DayRangeFields;
use App\Http\Requests\Events\EventFields;
use App\Http\Requests\PagedRequest;
use App\Services\Lists\DayRanges;
use App\Support\Contract\DayRange;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\QueryBoolean;
use App\Support\Events\CalendarFilter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of listing events (docs/design.md EVT-2, EVT-28, EVT-29, ADM-1, API-5): a span of days, open on
 * a side left out, or a preset of days, the filters, each optional, whether only what is still to come is
 * listed, and the page.
 */
#[Describes('Only events in one of these states, by their values with a comma between, as `draft,private`. A draft and a private event are listed only to a caller who reads every event; to any other caller a state keeps only the published and canceled events they may read. Left out for the calendar: the published events that are not private, and canceled ones until they are over.', field: 'state')]
#[Describes('Only events for this audience.', field: 'audience')]
#[Describes('The span\'s first day, where the organization is: only events with a meeting that starts on this day or later. Left out for a span open before.', field: 'from')]
#[Describes('Its last day, where the organization is: only events with a meeting that starts on this day or earlier, not before from, and where from is sent at most '.self::MOST_DAYS.' days after it. Left out for a span open after.', field: 'until', checkedBeyondRules: true)]
#[Describes(DayRange::DESCRIPTION, field: 'datePreset', checkedBeyondRules: true)]
#[Describes('Only events that name this category.', field: 'categoryId')]
#[Describes('Only events of this type.', field: 'type')]
#[Describes('Only classes of this course.', field: 'courseId')]
#[Describes('Only events held in this area.', field: 'areaId')]
#[Describes('Only events this person teaches.', field: 'instructorId')]
#[Describes('`true` for only the classes that need a teacher: coming, of a course, and with no instructor; `false` for only the events that do not. Left out for both.', field: 'needsTeacher')]
#[Describes('Only events that are free, where every price stated is zero and a person registers here or just comes, or only those that are not.', field: 'free')]
#[Describes('Only events a person comes to this way: none is what a person can simply come to.', field: 'registration')]
#[Describes('True for only the events still to come or under way: those with a meeting that has not ended by the server\'s clock. A list of what is coming asks it; a month or a week shows the whole of its days without it.', field: 'coming')]
#[Describes('True for only the events the signed-in caller is registered for, a registration that is not canceled; a caller nobody signed in has none.', field: 'mine')]
// Every caller may filter by state, so the filter asks no permission and is declared on the field it reads for
// most callers: one who does not read every event is kept to the published events, canceled or not, whose
// cancellation every caller is given, since the rows keep drafts and private events out. Such a caller asking for
// `state=draft` is answered an empty page, never a refusal.
#[Filter('state', reads: 'cancellation')]
#[Filter('audience', reads: 'whoCanCome')]
#[Filter('from', reads: 'meetings')]
#[Filter('until', reads: 'meetings')]
#[Filter('datePreset', reads: 'meetings')]
#[Filter('categoryId', reads: 'categories')]
#[Filter('type')]
#[Filter('courseId', reads: 'course')]
#[Filter('areaId', reads: 'place')]
#[Filter('instructorId', reads: 'instructors')]
#[Filter('needsTeacher', reads: 'instructors')]
#[Filter('free', reads: 'prices')]
#[Filter('registration')]
#[Filter('coming', reads: 'meetings')]
#[Filter('mine', reads: 'yours')]
#[DayRange(from: 'from', to: 'until', preset: 'datePreset', moments: false)]
final class ListEventsRequest extends ApiRequest
{
    use DayRangeFields;
    use PagedRequest;
    use SpanOfDays;

    /**
     * The span, the filters, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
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
            'free' => ['sometimes', new QueryBoolean],
            'registration' => ['sometimes', Rule::enum(EventRegistration::class)],
            'coming' => ['sometimes', new QueryBoolean],
            'mine' => ['sometimes', new QueryBoolean],
            'needsTeacher' => ['sometimes', new QueryBoolean],
            ...$this->pageRules(),
        ];
    }

    /**
     * The checks the rules cannot state: the span's ({@see SpanOfDays}), and a preset is not sent beside a
     * day.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return [...$this->presetCheck(), ...$this->spanChecks()];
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
        );
    }
}
