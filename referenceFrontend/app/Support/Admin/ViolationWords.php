<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\Violation;
use App\ApiClient\ViolationStatus;
use App\ApiClient\ViolationThreshold;
use App\Enums\Tone;

/**
 * What the admin's screens of violations say (docs/design.md VIO-1 to VIO-10): a violation's status and its
 * tone, a threshold reached, how long a type counts, and where a violation happened. A value a newer server
 * sends that this frontend's client does not know reads as its key in words ({@see Words::of()}).
 */
final class ViolationWords
{
    /** What a counting violation's status says. */
    public const string COUNTING = 'Counting';

    /** What an expired violation's status says. */
    public const string EXPIRED = 'No longer counts';

    /** What a withdrawn violation's status says. */
    public const string WITHDRAWN = 'Withdrawn';

    /**
     * The statuses the list's filter offers, by the value the API takes.
     *
     * @return array<string, string>
     */
    public static function statuses(): array
    {
        return [
            ViolationStatus::Counting->value => self::COUNTING,
            ViolationStatus::Expired->value => self::EXPIRED,
            ViolationStatus::Withdrawn->value => self::WITHDRAWN,
        ];
    }

    /**
     * A violation's status in words.
     *
     * @param  ViolationStatus|string  $status  The status, as a case of the client's enum or the text a newer server sent.
     */
    public static function status(ViolationStatus|string $status): string
    {
        return match ($status) {
            ViolationStatus::Counting => self::COUNTING,
            ViolationStatus::Expired => self::EXPIRED,
            ViolationStatus::Withdrawn => self::WITHDRAWN,
            default => Words::of($status),
        };
    }

    /**
     * A violation's status's colour: amber while it counts, grey otherwise.
     *
     * @param  ViolationStatus|string  $status  The status.
     */
    public static function tone(ViolationStatus|string $status): Tone
    {
        return $status === ViolationStatus::Counting ? Tone::Warning : Tone::Neutral;
    }

    /**
     * Whether a violation still counts.
     *
     * @param  Violation  $violation  The violation.
     */
    public static function counts(Violation $violation): bool
    {
        return $violation->status === ViolationStatus::Counting;
    }

    /**
     * Whether a violation is withdrawn, so nothing of it changes again.
     *
     * @param  Violation  $violation  The violation.
     */
    public static function withdrawn(Violation $violation): bool
    {
        return $violation->status === ViolationStatus::Withdrawn;
    }

    /**
     * The threshold a person's points reach, in words; null where they reach none.
     *
     * @param  ViolationThreshold|string  $threshold  The threshold, as a case of the client's enum or the text a newer server sent.
     */
    public static function threshold(ViolationThreshold|string $threshold): ?string
    {
        return match ($threshold) {
            ViolationThreshold::None => null,
            ViolationThreshold::Suspend => 'At the suspension threshold',
            ViolationThreshold::End => 'At the ending threshold',
            default => Words::of($threshold),
        };
    }

    /**
     * How long a violation of a type counts, in days.
     *
     * @param  int  $days  The type's days.
     */
    public static function countsFor(int $days): string
    {
        return SystemWords::count($days, 'day', 'days');
    }

    /**
     * A number of points.
     *
     * @param  int  $points  The points.
     */
    public static function points(int $points): string
    {
        return SystemWords::count($points, 'point', 'points');
    }

    /**
     * Where a violation happened: its tool, its area, or null where it names neither.
     *
     * @param  Violation  $violation  The violation.
     */
    public static function place(Violation $violation): ?string
    {
        return $violation->tool->name ?? $violation->area?->name;
    }

    /**
     * Who recorded a violation: the person, the key, or null where the answer names neither.
     *
     * @param  Violation  $violation  The violation.
     */
    public static function recordedBy(Violation $violation): ?string
    {
        return $violation->recordedBy->name ?? $violation->recordedByIntegrationKey?->name;
    }

    /**
     * What happened, cut short for a row of a table.
     *
     * @param  ?string  $happened  What happened, as the API gave it; null where it was not given.
     */
    public static function shortly(?string $happened): string
    {
        if ($happened === null) {
            return '—';
        }
        $line = preg_replace('/\s+/u', ' ', trim($happened)) ?? '';

        return mb_strlen($line) > 80 ? rtrim(mb_substr($line, 0, 79)).'…' : $line;
    }
}
