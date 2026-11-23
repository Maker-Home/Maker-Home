<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\EventPayArrangement;
use App\ApiClient\FlatPayPer;
use App\ApiClient\Money;
use App\ApiClient\PaidHours;
use App\ApiClient\PayArrangement;
use App\ApiClient\PayArrangementType;
use App\Support\Admin\MoneyAmount;
use App\Support\Admin\Words;

/**
 * How the instructors of a course or a class are paid, in one line, as the Instructor pay card says it
 * (docs/design.md INS-3): "Not set" where nothing is, "None" for a class taught unpaid, and for each other
 * type its name, its amount in the organization's currency or its percent, and what it is counted on. The
 * form offers the types in the order of {@see self::TYPES}, the flat fee first. A type a newer server sends
 * that this frontend does not know reads as its own words.
 */
final class PayArrangementWords
{
    /** Why a class's Edit draws its Instructor pay disabled while a range other than This event is chosen. */
    public const string THIS_EVENT_ONLY = 'Choose This event to change the instructor pay.';

    /** What a class's Edit says over its Instructor pay where the attendance was submitted with none set. */
    public const string SET_ONCE = 'Attendance is submitted and no pay was set. You can set it once, and it can\'t be changed after.';

    /** Each type the form offers, in its order, with its name. */
    public const array TYPES = [
        'flat' => 'Flat fee',
        'hourly' => 'Hourly',
        'perAttendee' => 'Per attendee',
        'feePercent' => 'Percent of fees',
        'none' => 'None',
    ];

    /**
     * The arrangement in one line.
     *
     * @param  PayArrangement|EventPayArrangement  $arrangement  The arrangement, as the API answered it.
     */
    public static function line(PayArrangement|EventPayArrangement $arrangement): string
    {
        $type = $arrangement->type;

        return match ($type) {
            null => 'Not set',
            PayArrangementType::None => 'None',
            PayArrangementType::Flat => 'Flat fee: '.self::amount($arrangement->amount).($arrangement->per === FlatPayPer::Meeting ? ' for each meeting' : ' for the class'),
            PayArrangementType::Hourly => 'Hourly: '.self::amount($arrangement->amount).' an hour, '.($arrangement->hours === PaidHours::Taught ? 'for the hours taught' : 'for the hours scheduled'),
            PayArrangementType::PerAttendee => 'Per attendee: '.self::amount($arrangement->amount).' for each person who attends',
            PayArrangementType::FeePercent => 'Percent of fees: '.($arrangement->percent ?? 0).'%'.($arrangement->materialsFeeCounts === true ? ', materials fee included' : ''),
            default => Words::of($type),
        };
    }

    /**
     * An amount as the card shows it.
     *
     * @param  ?Money  $amount  The amount; null only where the server sent none.
     */
    private static function amount(?Money $amount): string
    {
        return $amount === null ? '' : MoneyAmount::shown($amount->amount, $amount->currency);
    }
}
