<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\RegistrationBlock;
use App\ApiClient\RegistrationBlockRegistration;
use App\ApiClient\RegistrationBlockStatus;

/**
 * A block from registering for missed classes, and the no-shows behind it, in the words the admin's pages
 * use (docs/design.md EVT-21): a block's status as a short label with the kit's colour for it, a day as
 * the organization writes it (`Friday, December 18`), and the person's no-shows drawn from their blocks,
 * each class once, the newest first, with whether it may be excused or have its excuse cleared. A value a
 * newer server sends that this frontend's client does not know reads as its own words ({@see Words}).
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

    /** @var array<string, string> Each status's badge, by its value. */
    private const array BADGES = [
        'pending' => 'bg-warning-lt',
        'active' => 'bg-danger-lt',
    ];

    /** The badge of a status with no colour of its own. */
    private const string PLAIN_BADGE = 'bg-secondary-lt';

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
     * The kit's badge class of a block's status.
     *
     * @param  RegistrationBlockStatus|string  $status  The status, or the text of one this client does not know.
     */
    public static function badge(RegistrationBlockStatus|string $status): string
    {
        $value = $status instanceof RegistrationBlockStatus ? $status->value : $status;

        return 'badge '.(self::BADGES[$value] ?? self::PLAIN_BADGE);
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
     * The person's no-shows as their blocks name them: each block's no-show once, kept with the newest
     * block that names it, the class that ended last first.
     *
     * @param  list<RegistrationBlock>  $blocks  The person's blocks, the newest made first.
     * @return list<array{registration: RegistrationBlockRegistration, block: RegistrationBlock}>
     */
    public static function history(array $blocks): array
    {
        $rows = [];
        foreach ($blocks as $block) {
            $rows[$block->registration->id] ??= ['registration' => $block->registration, 'block' => $block];
        }
        $rows = array_values($rows);
        usort($rows, static fn (array $first, array $second): int => ($second['registration']->endsOn ?? '') <=> ($first['registration']->endsOn ?? ''));

        return $rows;
    }

    /**
     * Whether a no-show may be excused: the block it calls for waits or holds.
     *
     * @param  RegistrationBlock  $block  The newest block that names the no-show.
     */
    public static function excusable(RegistrationBlock $block): bool
    {
        return in_array($block->status, [RegistrationBlockStatus::Pending, RegistrationBlockStatus::Active], true);
    }

    /**
     * Whether a no-show's excuse may be cleared: its block was withdrawn and counts no no-shows, the one
     * trace of an excuse a block shows.
     *
     * @param  RegistrationBlock  $block  The newest block that names the no-show.
     */
    public static function excused(RegistrationBlock $block): bool
    {
        return $block->status === RegistrationBlockStatus::Withdrawn && $block->noShowCount === null;
    }
}
