<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Classes;

use App\ApiClient\TimeOfDay;
use App\ApiClient\Weekday;
use App\Support\Admin\FormInput;
use Illuminate\Http\Request;

/**
 * The days and the times of day ticked on a form that asks for a class (docs/design.md EVT-17): the boxes
 * `weekdays[]` and `timesOfDay[]`, as the server takes them, in the order of the week and of the day. A
 * value the server does not know is left out; none ticked is sent as an empty list, which means any.
 */
final class SuitingTimes
{
    /** The field of the days. */
    public const string WEEKDAYS = 'weekdays';

    /** The field of the times of day. */
    public const string TIMES = 'timesOfDay';

    /**
     * The days ticked.
     *
     * @param  Request  $request  The form.
     * @return list<Weekday>
     */
    public static function weekdays(Request $request): array
    {
        $ticked = FormInput::values($request, self::WEEKDAYS);

        return array_values(array_filter(Weekday::cases(), static fn (Weekday $day): bool => in_array($day->value, $ticked, true)));
    }

    /**
     * The times of day ticked.
     *
     * @param  Request  $request  The form.
     * @return list<TimeOfDay>
     */
    public static function timesOfDay(Request $request): array
    {
        $ticked = FormInput::values($request, self::TIMES);

        return array_values(array_filter(TimeOfDay::cases(), static fn (TimeOfDay $time): bool => in_array($time->value, $ticked, true)));
    }
}
