<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\EarningDetails;
use App\ApiClient\FlatPayPer;
use App\ApiClient\PaidHours;
use App\ApiClient\PayArrangementType;
use App\ApiClient\PersonEarning;
use App\ApiClient\PersonEarningStatus;
use App\ApiClient\PersonEarningType;
use App\Support\Admin\MembershipWords;
use App\Support\Admin\MoneyAmount;
use App\Support\Admin\Words;

/**
 * What a line of what an instructor earned says on the treasurer's page of instructor pay (docs/design.md
 * INS-4, INS-5): what it was worked from, in words, its amount with its sign, and its type. A pay line is
 * worked from the arrangement, in the words of the Instructor pay card ({@see PayArrangementWords}), and
 * then the facts that arrangement reads: the meetings of a flat fee for each meeting, the hours of pay by
 * the hour, the people of pay by the head, the fees of a percent of them, and the instructor's share of
 * what the class earned as a whole where it is not all of it. A correction says its reason instead. A
 * correction names the line it corrects by that line's type and amount, where the page has read it. A
 * line's status reads Waiting, Approved, or Paid with the day of its payment (INS-6). A reimbursement line says
 * what it was for, and one that names no class says so in place of the class (PAY-75).
 */
final class EarningWords
{
    /** The seconds of an hour. */
    private const int HOUR = 3600;

    /**
     * What the line was worked from, in one line.
     *
     * @param  PersonEarning  $line  The line.
     */
    public static function workedFrom(PersonEarning $line): string
    {
        if ($line->type !== PersonEarningType::Pay && $line->reason !== null) {
            return $line->reason;
        }
        if ($line->type === PersonEarningType::Reimbursement) {
            return $line->reimbursementRequest === null ? 'Paid back against a receipt' : 'Paid back against a receipt: '.$line->reimbursementRequest->name;
        }
        if ($line->details === null) {
            return $line->reason ?? '';
        }

        return implode(', ', [PayArrangementWords::line($line->details->terms), ...self::getDetails($line->details)]);
    }

    /**
     * What a line is about, in a few words: its class, or, for a reimbursement that names no class, what it was
     * for (PAY-75).
     *
     * @param  PersonEarning  $line  The line.
     */
    public static function about(PersonEarning $line): string
    {
        return $line->event->name ?? ('Reimbursement: '.($line->reimbursementRequest->name ?? 'no class'));
    }

    /**
     * The amount as the page shows it, with its sign: a correction may be below nothing.
     *
     * @param  PersonEarning  $line  The line.
     */
    public static function amount(PersonEarning $line): string
    {
        return MoneyAmount::shown($line->amount->amount, $line->amount->currency);
    }

    /**
     * The line's status: Waiting, Approved, or Paid with the day it was paid.
     *
     * @param  PersonEarning  $line  The line.
     */
    public static function status(PersonEarning $line): string
    {
        return match ($line->status) {
            PersonEarningStatus::Waiting => 'Waiting',
            PersonEarningStatus::Approved => 'Approved',
            PersonEarningStatus::Paid => $line->payment === null ? 'Paid' : 'Paid '.MembershipWords::day($line->payment->paidOn),
            default => Words::of($line->status),
        };
    }

    /**
     * The line's type: Pay, Correction naming the line it corrects, Reimbursement, or the void of one.
     *
     * @param  PersonEarning  $line  The line.
     * @param  array<string, PersonEarning>  $read  The lines the page read, by id, among which the corrected one may be.
     */
    public static function type(PersonEarning $line, array $read): string
    {
        if ($line->type === PersonEarningType::Pay) {
            return 'Pay';
        }
        if ($line->type === PersonEarningType::Reimbursement) {
            return $line->corrects === null ? 'Reimbursement' : 'Void of a reimbursement';
        }
        if ($line->type !== PersonEarningType::Correction) {
            return Words::of($line->type);
        }
        $corrected = $line->corrects === null ? null : ($read[$line->corrects] ?? null);
        if ($corrected === null) {
            return 'Correction';
        }

        return 'Correction of the '.($corrected->type === PersonEarningType::Pay ? 'pay' : 'correction').' of '.self::amount($corrected);
    }

    /**
     * The facts the line's arrangement reads, each in a few words.
     *
     * @param  EarningDetails  $facts  What the line was worked from.
     * @return list<string>
     */
    private static function getDetails(EarningDetails $facts): array
    {
        $terms = $facts->terms;
        $read = match ($terms->type) {
            PayArrangementType::Flat => $terms->per === FlatPayPer::Meeting ? [self::count($facts->meetings, 'meeting', 'meetings')] : [],
            PayArrangementType::Hourly => $terms->hours === PaidHours::Taught
                ? [self::hours($facts->taughtSeconds).' taught']
                : [self::hours($facts->scheduledSeconds).' scheduled'],
            PayArrangementType::PerAttendee => [self::count($facts->headCount, 'person', 'people')],
            PayArrangementType::FeePercent => [MoneyAmount::shown($facts->feesCollected->amount, $facts->feesCollected->currency).' in fees'],
            default => [],
        };
        $divided = $terms->type !== PayArrangementType::Hourly && $terms->type !== PayArrangementType::None && $terms->type !== null;
        if ($divided && $facts->percent !== 100) {
            $read[] = $facts->percent.'% share';
        }

        return $read;
    }

    /**
     * A count with its noun.
     *
     * @param  int  $count  How many.
     * @param  string  $one  The noun for one.
     * @param  string  $several  The noun for any other count.
     */
    private static function count(int $count, string $one, string $several): string
    {
        return $count.' '.($count === 1 ? $one : $several);
    }

    /**
     * Seconds as hours, to two decimals at most: "1 hour", "2.5 hours".
     *
     * @param  int  $seconds  The seconds.
     */
    private static function hours(int $seconds): string
    {
        $hours = rtrim(rtrim(number_format($seconds / self::HOUR, 2, '.', ''), '0'), '.');

        return $hours.' '.($hours === '1' ? 'hour' : 'hours');
    }
}
