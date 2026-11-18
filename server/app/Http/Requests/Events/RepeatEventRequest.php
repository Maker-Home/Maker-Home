<?php

declare(strict_types=1);

namespace App\Http\Requests\Events;

use App\Enums\Events\EventRepeatPattern;
use App\Http\Requests\ApiRequest;
use App\Services\Events\EventRepeats;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of repeating an event (docs/design.md EVT-15): the pattern, the weeks between repeats where it
 * is every so many weeks, and how many repeats.
 */
#[Describes('How it repeats, on the organization\'s calendar, at the same time of day. A fifth weekday repeats only as the last.', field: 'pattern')]
#[Describes('The weeks between two repeats, sent exactly for the pattern everyWeeks.', field: 'weeks', checkedBeyondRules: true)]
#[Describes('How many repeats to make, each an event of its own.', field: 'times')]
#[Describes(EventFields::DOUBLE_BOOKING_WORDS, field: 'allowDoubleBooking')]
#[Example(['pattern' => 'everyWeeks', 'weeks' => 1, 'times' => 52])]
final class RepeatEventRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'pattern' => ['required', Rule::enum(EventRepeatPattern::class)],
            'weeks' => ['sometimes', 'integer:strict', 'min:1', 'max:'.EventRepeats::MOST_WEEKS],
            'times' => ['required', 'integer:strict', 'min:1', 'max:'.EventRepeats::MOST_TIMES],
            ...EventFields::doubleBookingRules(),
        ];
    }

    /**
     * The checks the rules cannot state: the weeks are sent exactly for every so many weeks.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return [
            'weeks' => function (Validator $validator): void {
                $everyWeeks = $this->input('pattern') === EventRepeatPattern::EveryWeeks->value;
                if ($everyWeeks !== $this->has('weeks')) {
                    $validator->errors()->add('weeks', $everyWeeks ? 'Say how many weeks lie between two repeats.' : 'Weeks are sent only for the pattern everyWeeks.');
                }
            },
        ];
    }

    /**
     * The pattern.
     */
    public function pattern(): EventRepeatPattern
    {
        return EventRepeatPattern::from((string) $this->validated('pattern'));
    }

    /**
     * The weeks between two repeats; one where the pattern is monthly.
     */
    public function weeks(): int
    {
        return (int) $this->validated('weeks', 1);
    }

    /**
     * How many repeats.
     */
    public function times(): int
    {
        return (int) $this->validated('times');
    }

    /**
     * Whether a double booking is saved.
     */
    public function allowDoubleBooking(): bool
    {
        return EventFields::allowDoubleBooking($this);
    }
}
