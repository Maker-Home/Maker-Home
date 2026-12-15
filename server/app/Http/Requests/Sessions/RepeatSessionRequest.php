<?php

declare(strict_types=1);

namespace App\Http\Requests\Sessions;

use App\Enums\Sessions\RecurrenceFrequency;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Sessions\RecurrenceRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of repeating a session (docs/design.md EVT-15): its recurrence, in the parts of the calendar
 * standard's rule that the organization offers, ending after a count, on a day or never, and whether a
 * double booking is saved.
 */
#[Describes('How it recurs, in the calendar standard\'s terms (RFC 5545), from the session\'s start, each session at the same time of day where the organization is. It is kept on the run\'s first session, in place of any rule the run had. Sent with neither count nor until, it never ends: the sessions within the setting sessionRecurrenceDaysAhead\'s days of today are made, at most 366, and a daily job makes each next one; such a run is not repeated again.', field: 'recurrence', checkedBeyondRules: true)]
#[Describes('How often: daily, weekly, monthly or yearly. A yearly one repeats on the month and day of the session\'s start.', field: 'recurrence.frequency')]
#[Describes('Every so many of them, 1 to 99. Left out, it is 1.', field: 'recurrence.interval')]
#[Describes('For weekly, one to seven weekdays, MO to SU, each once, that include the session\'s; left out, it is that weekday. For monthly, one numbered weekday instead of byMonthDay: the session\'s weekday with its place in the month, 1 to 4, or -1 where it is the last such weekday of its month, such as 2SA or -1FR; a fifth weekday is sent only as -1. Never for daily or yearly.', field: 'recurrence.byDay', checkedBeyondRules: true)]
#[Describes('A weekday code.', field: 'recurrence.byDay.*')]
#[Describes('For monthly, one day of the month instead of byDay: the session\'s. A month that lacks it is skipped. Never for any other frequency.', field: 'recurrence.byMonthDay', checkedBeyondRules: true)]
#[Describes('A day of the month.', field: 'recurrence.byMonthDay.*')]
#[Describes('How many sessions it holds, 2 to 367, counting the session repeated. Sent instead of until, or neither for a recurrence that never ends.', field: 'recurrence.count')]
#[Describes('The day it ends, where the organization is, after the day the session starts; the sessions on that day are made. Sent instead of count, or neither for a recurrence that never ends.', field: 'recurrence.until', checkedBeyondRules: true)]
#[Describes(SessionFields::DOUBLE_BOOKING_WORDS, field: 'allowDoubleBooking')]
#[Example(['recurrence' => ['frequency' => 'weekly', 'interval' => 2, 'byDay' => ['TU', 'TH'], 'count' => 10]])]
final class RepeatSessionRequest extends ApiRequest
{
    /** @var ?array<string, string> The faults of the recurrence's shape, by field, once worked out. */
    private ?array $shapeFaults = null;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'recurrence' => ['required', 'array'],
            'recurrence.frequency' => ['required', Rule::enum(RecurrenceFrequency::class)],
            'recurrence.interval' => ['sometimes', 'integer:strict', 'min:1', 'max:'.RecurrenceRule::MOST_INTERVAL],
            'recurrence.byDay' => ['sometimes', 'list', 'min:1', 'max:7'],
            'recurrence.byDay.*' => ['string', 'distinct', 'regex:/^(-1|[1-4])?(MO|TU|WE|TH|FR|SA|SU)$/'],
            'recurrence.byMonthDay' => ['sometimes', 'list', 'min:1', 'max:1'],
            'recurrence.byMonthDay.*' => ['integer:strict', 'min:1', 'max:31'],
            'recurrence.count' => ['sometimes', 'integer:strict', 'min:'.RecurrenceRule::FEWEST_COUNT, 'max:'.(RecurrenceRule::MOST_EVENTS + 1)],
            'recurrence.until' => ['sometimes', 'string', SessionFields::DAY_FORMAT],
            ...SessionFields::doubleBookingRules(),
        ];
    }

    /**
     * The checks the rules cannot state: which days each frequency names and in what form, and that no more
     * than one end is given, as {@see RecurrenceRule::shapeFaults()} holds every recurrence to them.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        $checks = [];
        foreach (['recurrence', 'recurrence.byDay', 'recurrence.byMonthDay', 'recurrence.until'] as $field) {
            $checks[$field] = function (Validator $validator) use ($field): void {
                // Worked out once, where the rules hold, before any check adds its fault.
                $this->shapeFaults ??= $validator->errors()->isEmpty() ? RecurrenceRule::shapeFaults($this->frequency(), $this->byDay(), $this->byMonthDay(), $this->sessionCount() !== null, $this->endDay() !== null) : [];
                if (isset($this->shapeFaults[$field])) {
                    $validator->errors()->add($field, $this->shapeFaults[$field]);
                }
            };
        }

        return $checks;
    }

    /**
     * How often.
     */
    public function frequency(): RecurrenceFrequency
    {
        return RecurrenceFrequency::from((string) $this->input('recurrence.frequency'));
    }

    /**
     * Every so many of them; 1 where it is left out.
     */
    public function repeatInterval(): int
    {
        return (int) $this->input('recurrence.interval', 1);
    }

    /**
     * The weekdays named; empty for none.
     *
     * @return list<string>
     */
    public function byDay(): array
    {
        $days = $this->input('recurrence.byDay', []);

        return is_array($days) ? array_values(array_map(static fn (mixed $day): string => is_string($day) ? $day : '', $days)) : [];
    }

    /**
     * The days of the month named; empty for none.
     *
     * @return list<int>
     */
    public function byMonthDay(): array
    {
        $days = $this->input('recurrence.byMonthDay', []);

        return is_array($days) ? array_values(array_map(static fn (mixed $day): int => is_int($day) ? $day : 0, $days)) : [];
    }

    /**
     * How many sessions it holds; null where it is not given.
     */
    public function sessionCount(): ?int
    {
        $count = $this->input('recurrence.count');

        return is_int($count) ? $count : null;
    }

    /**
     * The day it ends, `Y-m-d`; null where it is not given.
     */
    public function endDay(): ?string
    {
        $until = $this->input('recurrence.until');

        return is_string($until) ? $until : null;
    }

    /**
     * Whether a double booking is saved.
     */
    public function allowDoubleBooking(): bool
    {
        return SessionFields::allowDoubleBooking($this);
    }
}
