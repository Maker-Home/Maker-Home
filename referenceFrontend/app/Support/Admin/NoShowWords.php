<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\NoShowAppealStatus;
use App\ApiClient\PersonNoShow;
use App\ApiClient\RegistrationBlock;
use App\ApiClient\RegistrationBlockStatus;
use App\ApiClient\RegistrationNoShow;
use App\Enums\Tone;

/**
 * A block from registering for missed classes, and the no-shows behind it, in the words the admin's pages
 * use (docs/design.md EVT-21): a block's status as a short label with the kit's colour for it, a day as
 * the organization writes it (`Friday, December 18`), and a no-show's step and whether an excuse stands
 * on it. A value a newer server sends that this frontend's client does not know reads as its own words
 * ({@see Words}).
 */
final class NoShowWords
{
    /** How a day is shown: the weekday, the month and the day, as the server writes a block's end. */
    private const string DAY_SHOWN = 'l, F j';

    /** @var array<string, string> Each status's words, by its value. */
    private const array STATUSES = [
        'pending' => 'Waiting',
        'active' => 'Active',
        'ended' => 'Ended',
        'declined' => 'Declined',
        'withdrawn' => 'Withdrawn',
    ];

    /** @var array<string, string> Each status of an appeal in words, by its value (EVT-22). */
    private const array APPEAL_STATUSES = [
        'pending' => 'Waiting',
        'granted' => 'Granted',
        'declined' => 'Declined',
        'withdrawn' => 'Withdrawn',
    ];

    /** @var array<string, Tone> Each status's tone, by its value. */
    private const array TONES = [
        'pending' => Tone::Warning,
        'active' => Tone::Danger,
    ];

    /** @var array<string, Tone> Each appeal's status's tone, by its value. */
    private const array APPEAL_TONES = [
        'pending' => Tone::Warning,
        'granted' => Tone::Success,
    ];

    /** The tone of a status with no colour of its own. */
    private const Tone PLAIN_TONE = Tone::Neutral;

    /**
     * Every status in words, by its value, in the order a choice offers them.
     *
     * @return array<string, string>
     */
    public static function statuses(): array
    {
        return self::STATUSES;
    }

    /**
     * A block's status in words.
     *
     * @param  RegistrationBlockStatus|string  $status  The status, or the text of one this client does not know.
     */
    public static function status(RegistrationBlockStatus|string $status): string
    {
        $value = $status instanceof RegistrationBlockStatus ? $status->value : $status;

        return self::STATUSES[$value] ?? Words::of($value);
    }

    /**
     * An appeal's status in words (EVT-22).
     *
     * @param  NoShowAppealStatus|string  $status  The status, or the text of one this client does not know.
     */
    public static function appealStatus(NoShowAppealStatus|string $status): string
    {
        $value = $status instanceof NoShowAppealStatus ? $status->value : $status;

        return self::APPEAL_STATUSES[$value] ?? Words::of($value);
    }

    /**
     * Whether a no-show has an appeal that waits (EVT-22), which its row reads as "Appealed".
     *
     * @param  RegistrationNoShow  $noShow  The no-show.
     */
    public static function appealWaits(RegistrationNoShow $noShow): bool
    {
        return $noShow->appeal !== null && $noShow->appeal->status === NoShowAppealStatus::Pending;
    }

    /**
     * The tone of a block's status.
     *
     * @param  RegistrationBlockStatus|string  $status  The status, or the text of one this client does not know.
     */
    public static function tone(RegistrationBlockStatus|string $status): Tone
    {
        $value = $status instanceof RegistrationBlockStatus ? $status->value : $status;

        return self::TONES[$value] ?? self::PLAIN_TONE;
    }

    /**
     * The tone of an appeal's status (EVT-22).
     *
     * @param  NoShowAppealStatus|string  $status  The status, or the text of one this client does not know.
     */
    public static function appealTone(NoShowAppealStatus|string $status): Tone
    {
        $value = $status instanceof NoShowAppealStatus ? $status->value : $status;

        return self::APPEAL_TONES[$value] ?? self::PLAIN_TONE;
    }

    /**
     * A moment as the day it falls on where the organization is: `Friday, December 18`.
     *
     * @param  ?\DateTimeImmutable  $moment  The moment, or null where there is none.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    public static function day(?\DateTimeImmutable $moment, \DateTimeZone $zone): string
    {
        return $moment === null ? '—' : $moment->setTimezone($zone)->format(self::DAY_SHOWN);
    }

    /**
     * A day the API gives (year-month-day) as the organization writes it: `Friday, December 18`.
     *
     * @param  ?string  $day  The day, or null where there is none.
     * @return string The day in words; the text as given where it is not a day.
     */
    public static function calendarDay(?string $day): string
    {
        if ($day === null || $day === '') {
            return '—';
        }
        $read = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);

        return $read === false || $read->format('Y-m-d') !== $day ? $day : $read->format(self::DAY_SHOWN);
    }

    /**
     * A block's length in words: `60 days`.
     *
     * @param  RegistrationBlock  $block  The block.
     */
    public static function length(RegistrationBlock $block): string
    {
        return $block->days === null ? '—' : $block->days.' days';
    }

    /**
     * Why a block was declined or ended, where it says.
     *
     * @param  RegistrationBlock  $block  The block.
     */
    public static function reason(RegistrationBlock $block): string
    {
        return $block->declineReason ?? $block->endReason ?? '';
    }

    /**
     * Whether a no-show counts, in words: `No-show 2` with its step on the ladder where it counts, else
     * `Does not count`.
     *
     * @param  RegistrationNoShow  $noShow  The no-show.
     */
    public static function counts(RegistrationNoShow $noShow): string
    {
        if (! $noShow->counts) {
            return 'Does not count';
        }

        return $noShow->step === null ? 'No-show' : 'No-show '.$noShow->step;
    }

    /**
     * Whether an excuse stands on a no-show.
     *
     * @param  PersonNoShow  $row  The no-show as the person's history gives it.
     */
    public static function excused(PersonNoShow $row): bool
    {
        return $row->noShowExcuse !== null || $row->noShow->excusedAt !== null;
    }
}
