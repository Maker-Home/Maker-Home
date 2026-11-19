<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching\Pay;

use App\ApiClient\EarningQuestion;
use App\ApiClient\Money;
use App\ApiClient\TaughtMeeting;
use App\Http\Controllers\Admin\Events\ClassTimeCard;
use App\Support\Admin\MembershipWords;
use App\Support\Admin\MoneyAmount;

/**
 * What the instructor's page of their pay says (docs/design.md INS-7): a figure the server added up, each
 * currency apart and in the server's order, never added to another; a meeting's day, its scheduled times
 * and the times this instructor recorded, in the organization's time zone; and where a question on a line
 * stands. Nothing here adds, subtracts or works anything out.
 */
final class PayWords
{
    /** What a figure says where the server gives no amount in any currency. */
    public const string NOTHING = 'Nothing';

    /** What a time this instructor did not record says. */
    public const string NOT_RECORDED = 'Not recorded. The scheduled time stands.';

    /** What a line with an open question says. */
    public const string WILL_ANSWER = 'The treasurer will answer here.';

    /**
     * Amounts the server gave, one for each currency, each as a page shows it, joined in the order given.
     *
     * @param  list<Money>  $amounts  The amounts.
     */
    public static function amounts(array $amounts): string
    {
        if ($amounts === []) {
            return self::NOTHING;
        }

        return implode(', ', array_map(static fn (Money $money): string => MoneyAmount::shown($money->amount, $money->currency), $amounts));
    }

    /**
     * A meeting's words: its day, when it was scheduled, and when this instructor started and ended it,
     * each with its day where it falls on another than the meeting's.
     *
     * @param  TaughtMeeting  $meeting  The meeting.
     * @param  \DateTimeZone  $zone  The organization's zone.
     * @return array{day: string, scheduled: string, started: string, ended: string}
     */
    public static function meeting(TaughtMeeting $meeting, \DateTimeZone $zone): array
    {
        $starts = $meeting->scheduledStartsAt->setTimezone($zone);

        return [
            'day' => $starts->format(ClassTimeCard::DAY.' Y'),
            'scheduled' => $starts->format(ClassTimeCard::TIME).' to '.$meeting->scheduledEndsAt->setTimezone($zone)->format(ClassTimeCard::TIME),
            'started' => self::time($meeting->startedAt, $starts, $zone),
            'ended' => self::time($meeting->stoppedAt, $starts, $zone),
        ];
    }

    /**
     * When a question was asked, as "Asked" and its day, in the organization's time zone.
     *
     * @param  EarningQuestion  $question  The question.
     * @param  \DateTimeZone  $zone  The organization's zone.
     */
    public static function asked(EarningQuestion $question, \DateTimeZone $zone): string
    {
        return 'Asked '.MembershipWords::day($question->askedAt->setTimezone($zone)->format('Y-m-d')).'.';
    }

    /**
     * A time recorded, or that none was.
     *
     * @param  ?\DateTimeImmutable  $moment  The time; null for not recorded.
     * @param  \DateTimeImmutable  $day  The meeting's scheduled start, in the zone.
     * @param  \DateTimeZone  $zone  The organization's zone.
     */
    private static function time(?\DateTimeImmutable $moment, \DateTimeImmutable $day, \DateTimeZone $zone): string
    {
        if ($moment === null) {
            return self::NOT_RECORDED;
        }
        $local = $moment->setTimezone($zone);

        return $local->format('Y-m-d') === $day->format('Y-m-d') ? $local->format(ClassTimeCard::TIME) : $local->format(ClassTimeCard::DAY.', '.ClassTimeCard::TIME);
    }
}
