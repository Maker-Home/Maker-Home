<?php

declare(strict_types=1);

namespace App\Support\HardwareReleases;

use App\Models\Hardware\Hardware;
use App\Models\HardwareReleases\HardwareRelease;
use App\Services\HardwareReleases\HardwareReleases;
use App\Support\Hardware\ReportedFault;
use Carbon\CarbonImmutable;

/**
 * Whether the order a piece of hardware keeps to run a release stands (docs/design.md HW-15, INT-14): the
 * one rule, read by the piece's state read, by the two reads it makes with its own key, and by the answer
 * that says an update was not taken. Worked out when asked, from the order kept on the piece, its release,
 * the version the piece last stated and the moment, and never stored.
 *
 * An order stands while all of these hold: the piece keeps an order for a release on file of its own type;
 * the piece is not retired; it was made less than {@see STANDS_SECONDS} ago; and the piece does not state
 * the release's version, by the reader's ordering ({@see ReleaseVersion::compare()}), so 0.4 stated ends an
 * order for 0.4.0. A release deleted takes its orders with it ({@see HardwareReleases::remove()}).
 *
 * An order that ended by its time with the piece stating another version was not taken; one whose version
 * the piece states was taken, and is neither.
 *
 * While an order stands, the text of the last fault of the part {@see UPDATE_PART} the piece reports is kept
 * with the order ({@see faultToKeep()}), since a reader clears its own fault once the order ends; the answer
 * that says an update was not taken gives it.
 */
final class ReleaseOrder
{
    /** How long an order stands, in seconds: 24 hours. */
    public const int STANDS_SECONDS = 86_400;

    /** The part a piece names in a fault of its update. */
    public const string UPDATE_PART = 'update';

    /**
     * Whether the piece's order stands at a moment.
     *
     * @param  Hardware  $piece  The piece, as read with its order.
     * @param  ?HardwareRelease  $release  The release its order names; null where it names none or it was not read.
     * @param  ?string  $stated  The version the piece last stated; null where it stated none.
     * @param  \DateTimeInterface  $now  The moment.
     */
    public static function stands(Hardware $piece, ?HardwareRelease $release, ?string $stated, \DateTimeInterface $now): bool
    {
        $endsAt = self::endsAt($piece, $release);

        return $endsAt !== null && $release !== null && ! self::taken($release, $stated) && CarbonImmutable::instance($now)->lessThan($endsAt);
    }

    /**
     * Whether the piece's order ended by its time with the piece stating another version: the update was
     * not taken. A retired piece's order is neither standing nor not taken.
     *
     * @param  Hardware  $piece  The piece, as read with its order.
     * @param  ?HardwareRelease  $release  The release its order names; null where it names none or it was not read.
     * @param  ?string  $stated  The version the piece last stated; null where it stated none.
     * @param  \DateTimeInterface  $now  The moment.
     */
    public static function notTaken(Hardware $piece, ?HardwareRelease $release, ?string $stated, \DateTimeInterface $now): bool
    {
        $endsAt = self::endsAt($piece, $release);

        return $endsAt !== null && $release !== null && ! self::taken($release, $stated) && ! CarbonImmutable::instance($now)->lessThan($endsAt);
    }

    /**
     * The text of a fault of the update a report gives the piece's order to keep: the first fault of the part
     * {@see UPDATE_PART} in the report, where the order stands and it differs from the text kept. Null where
     * the order keeps what it has: no such fault, the same text, or no order standing.
     *
     * @param  Hardware  $piece  The piece, as read with its order.
     * @param  ?HardwareRelease  $release  The release its order names; null where it names none or it was not read.
     * @param  ?string  $stated  The version the piece last stated; null where it stated none.
     * @param  \DateTimeInterface  $now  The moment of the report.
     * @param  list<ReportedFault>  $faults  The faults the piece reports, checked for card numbers already.
     */
    public static function faultToKeep(Hardware $piece, ?HardwareRelease $release, ?string $stated, \DateTimeInterface $now, array $faults): ?string
    {
        foreach ($faults as $fault) {
            if ($fault->part === self::UPDATE_PART) {
                return $fault->text !== $piece->release_fault && self::stands($piece, $release, $stated, $now) ? $fault->text : null;
            }
        }

        return null;
    }

    /**
     * When the piece's order ends by its time; null where it keeps no order for that release of its own
     * type, or is retired.
     *
     * @param  Hardware  $piece  The piece.
     * @param  ?HardwareRelease  $release  The release its order names.
     */
    private static function endsAt(Hardware $piece, ?HardwareRelease $release): ?CarbonImmutable
    {
        if ($release === null || $piece->release_id === null || $piece->release_id !== $release->id || $piece->release_ordered_at === null || $piece->retired_at !== null || $piece->type !== $release->hardware_type) {
            return null;
        }

        return $piece->release_ordered_at->addSeconds(self::STANDS_SECONDS);
    }

    /**
     * Whether the piece states the release's version, by the reader's ordering.
     *
     * @param  HardwareRelease  $release  The release.
     * @param  ?string  $stated  The version the piece last stated; null for none.
     */
    private static function taken(HardwareRelease $release, ?string $stated): bool
    {
        return $stated !== null && ReleaseVersion::numbered($stated) && ReleaseVersion::compare($stated, $release->version) === 0;
    }
}
