<?php

declare(strict_types=1);

namespace App\Http\Requests\Hours;

use App\Enums\SessionRequests\Weekday;
use App\Http\Requests\ApiRequest;
use App\Support\Hours\WeeklyHours;
use App\Support\Refusal;
use Illuminate\Validation\Rule;

/**
 * The field `hours` of an input (docs/design.md ACC-16): a week's periods, sent whole, in the one shape an
 * area's hours and a plan's take, with the words the contract gives each of its fields.
 */
final readonly class HoursFields
{
    /** The words of the field itself. */
    public const string WORDS = 'The weekly periods it is open in, at most twenty-one, sent whole; empty for every hour. Times are wall-clock in the organization\'s time zone. Two periods of one day may touch, one closing at 12:00 and the next opening at 12:00, and may not overlap: an overlap, a period that does not close after it opens, and a time not of the form HH:MM are refused as invalidArgument, naming the field at fault.';

    /** The words of a period's day. */
    public const string DAY_WORDS = 'The day of the period.';

    /** The words of a period's opening. */
    public const string OPENS_WORDS = 'When it opens, as HH:MM in 24-hour time, 00:00 to 23:59.';

    /** The words of a period's closing. */
    public const string CLOSES_WORDS = 'When it closes, as HH:MM in 24-hour time, 00:01 to 24:00, after it opens. 24:00 is the end of the day; a period past midnight is sent as two, one on each day.';

    /**
     * The rules of the field.
     *
     * @param  bool  $optional  Whether it may be left out; otherwise it must be sent.
     * @return array<string, list<mixed>>
     */
    public static function rules(bool $optional): array
    {
        return [
            WeeklyHours::FIELD => [$optional ? 'sometimes' : 'present', 'list', 'max:'.WeeklyHours::MOST],
            WeeklyHours::FIELD.'.*' => ['array'],
            WeeklyHours::FIELD.'.*.dayOfWeek' => ['required', Rule::enum(Weekday::class)],
            WeeklyHours::FIELD.'.*.opens' => ['required', 'string'],
            WeeklyHours::FIELD.'.*.closes' => ['required', 'string'],
        ];
    }

    /**
     * The hours as sent, checked.
     *
     * @param  ApiRequest  $request  The request, validated by {@see rules()}.
     * @return WeeklyHours|Refusal|null The hours; a refusal with code `invalidArgument` from {@see WeeklyHours::check()};
     *                                  null where the field was not sent.
     */
    public static function hours(ApiRequest $request): WeeklyHours|Refusal|null
    {
        if (! array_key_exists(WeeklyHours::FIELD, $request->validated())) {
            return null;
        }
        $sent = [];
        foreach ((array) $request->validated(WeeklyHours::FIELD) as $period) {
            $period = (array) $period;
            $sent[] = ['dayOfWeek' => Weekday::from((string) $period['dayOfWeek']), 'opens' => (string) $period['opens'], 'closes' => (string) $period['closes']];
        }

        return WeeklyHours::check($sent);
    }
}
