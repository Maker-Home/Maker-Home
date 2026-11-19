<?php

declare(strict_types=1);

namespace App\Http\Requests\Calendar;

use App\Enums\Events\EventRegistration;
use App\Enums\Events\EventType;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Events\EventFields;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\QueryBoolean;
use App\Support\Events\CalendarFilter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of reading the calendar (docs/design.md EVT-2, EVT-28, EVT-29, API-5): a span of days, the
 * filters, each optional, whether only what is still to come is listed, and the page.
 */
#[Describes('The span\'s first day, where the organization is.', field: 'from')]
#[Describes('Its last day, where the organization is: not before from, and at most 92 days after it.', field: 'until', checkedBeyondRules: true)]
#[Describes('Only events that name this category.', field: 'categoryId')]
#[Describes('Only events of this type.', field: 'type')]
#[Describes('Only classes of this course.', field: 'courseId')]
#[Describes('Only events this person teaches.', field: 'instructorId')]
#[Describes('`true` for only the classes that need a teacher: coming, of a course, and with no instructor; `false` for only the events that do not. Left out for both.', field: 'needsTeacher')]
#[Describes('Only events that are free, where every price stated is zero and a person registers here or just comes, or only those that are not.', field: 'free')]
#[Describes('Only events a person comes to this way: none is what a person can simply come to.', field: 'registration')]
#[Describes('True for only the events still to come or under way: those with a meeting that has not ended by the server\'s clock. A list of what is coming asks it; a month or a week shows the whole of its days without it.', field: 'coming')]
#[Describes('True for only the events the signed-in caller is registered for, a registration that is not canceled; a caller nobody signed in has none.', field: 'mine')]
#[Filter('from', reads: 'meetings')]
#[Filter('until', reads: 'meetings')]
#[Filter('categoryId', reads: 'categories')]
#[Filter('type')]
#[Filter('courseId', reads: 'course')]
#[Filter('instructorId', reads: 'instructors')]
#[Filter('needsTeacher', reads: 'instructors')]
#[Filter('free', reads: 'prices')]
#[Filter('registration')]
#[Filter('coming', reads: 'meetings')]
#[Filter('mine', reads: 'yours')]
final class ListEventsRequest extends ApiRequest
{
    use PagedRequest;

    /** The most days a span lasts past its first. */
    public const int MOST_DAYS = 92;

    /**
     * The span, the filters, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'from' => ['required', 'string', EventFields::DAY_FORMAT],
            'until' => ['required', 'string', EventFields::DAY_FORMAT],
            'categoryId' => ['sometimes', 'string', EventFields::ID_PATTERN],
            'type' => ['sometimes', Rule::enum(EventType::class)],
            'courseId' => ['sometimes', 'string', EventFields::ID_PATTERN],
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
     * The checks the rules cannot state: the span ends on or after its first day, at most 92 days after it.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return [
            'until' => function (Validator $validator): void {
                $from = $this->input('from');
                $until = $this->input('until');
                if (! $validator->errors()->isEmpty() || ! is_string($from) || ! is_string($until)) {
                    return;
                }
                $days = (int) round(((new \DateTimeImmutable($until.' 12:00', new \DateTimeZone('UTC')))->getTimestamp() - (new \DateTimeImmutable($from.' 12:00', new \DateTimeZone('UTC')))->getTimestamp()) / 86400);
                if ($days < 0 || $days > self::MOST_DAYS) {
                    $validator->errors()->add('until', 'The span ends on or after its first day, and at most '.self::MOST_DAYS.' days after it.');
                }
            },
        ];
    }

    /**
     * The calendar asked for.
     */
    public function filter(): CalendarFilter
    {
        $text = fn (string $field): ?string => is_string($this->validated($field)) ? (string) $this->validated($field) : null;
        $type = $text('type');
        $registration = $text('registration');
        $free = $this->validated('free');
        $coming = $this->validated('coming');
        $mine = $this->validated('mine');
        $needsTeacher = $this->validated('needsTeacher');

        return new CalendarFilter(
            from: (string) $this->validated('from'),
            until: (string) $this->validated('until'),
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
        );
    }
}
