<?php

declare(strict_types=1);

namespace App\Http\Requests\Hours;

use App\Enums\ClassRequests\Weekday;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Hours\WeeklyHours;
use App\Support\Refusal;
use Illuminate\Validation\Rule;

/**
 * The input of setting a plan's or an area's weekly hours (docs/design.md ACC-16): the periods, sent whole.
 */
#[Describes('The weekly periods it is open in, at most twenty-one, sent whole; empty for every hour. Times are wall-clock in the organization\'s time zone. Two periods of one day may touch, one closing at 12:00 and the next opening at 12:00, and may not overlap: an overlap, a period that does not close after it opens, and a time not of the form HH:MM are refused as malformed, naming the field at fault.', field: 'hours')]
#[Describes('The day of the period.', field: 'hours.*.dayOfWeek')]
#[Describes('When it opens, as HH:MM in 24-hour time, 00:00 to 23:59.', field: 'hours.*.opens')]
#[Describes('When it closes, as HH:MM in 24-hour time, 00:01 to 24:00, after it opens. 24:00 is the end of the day; a period past midnight is sent as two, one on each day.', field: 'hours.*.closes')]
#[Example(['hours' => [['dayOfWeek' => 'monday', 'opens' => '09:00', 'closes' => '21:00'], ['dayOfWeek' => 'saturday', 'opens' => '10:00', 'closes' => '18:00']]])]
final class SetHoursRequest extends ApiRequest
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
            'hours' => ['present', 'list', 'max:'.WeeklyHours::MOST],
            'hours.*' => ['array'],
            'hours.*.dayOfWeek' => ['required', Rule::enum(Weekday::class)],
            'hours.*.opens' => ['required', 'string'],
            'hours.*.closes' => ['required', 'string'],
        ];
    }

    /**
     * The hours as checked.
     *
     * @return WeeklyHours|Refusal The hours, or a refusal with code `malformed` from {@see WeeklyHours::check()}.
     */
    public function hours(): WeeklyHours|Refusal
    {
        $sent = [];
        foreach ((array) $this->validated('hours') as $period) {
            $period = (array) $period;
            $sent[] = ['dayOfWeek' => Weekday::from((string) $period['dayOfWeek']), 'opens' => (string) $period['opens'], 'closes' => (string) $period['closes']];
        }

        return WeeklyHours::check($sent);
    }
}
