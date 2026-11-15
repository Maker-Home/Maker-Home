<?php

declare(strict_types=1);

namespace App\Support\Admin;

/**
 * How long ago a moment was, in plain words, for a page that says when something last happened: "Just
 * now", "5 minutes ago", "3 hours ago", "2 days ago". A moment still to come, as from a clock a little
 * ahead, is just now.
 */
final readonly class HowLongAgo
{
    /**
     * The words for a moment, seen from another.
     *
     * @param  \DateTimeInterface  $then  The moment.
     * @param  \DateTimeInterface  $now  The moment it is seen from.
     */
    public static function of(\DateTimeInterface $then, \DateTimeInterface $now): string
    {
        $seconds = $now->getTimestamp() - $then->getTimestamp();
        if ($seconds < 60) {
            return 'Just now';
        }
        $minutes = intdiv($seconds, 60);
        if ($minutes < 60) {
            return self::counted($minutes, 'minute');
        }
        $hours = intdiv($minutes, 60);
        if ($hours < 24) {
            return self::counted($hours, 'hour');
        }

        return self::counted(intdiv($hours, 24), 'day');
    }

    /**
     * A count of a unit, ago.
     *
     * @param  int  $count  How many, at least one.
     * @param  string  $unit  The unit, in the singular.
     */
    private static function counted(int $count, string $unit): string
    {
        return $count.' '.$unit.($count === 1 ? '' : 's').' ago';
    }
}
