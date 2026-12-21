<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\Session;

/**
 * Where a class stands for its instructor's card (docs/design.md POR-12), worked out at each read from what the
 * class answers, its roster and the person's own time at it, never kept. Before: check-in has not opened
 * (`checkInOpensAt`, the class's start where the server gives none) and nobody has arrived, since a person checked
 * in early, confirmed as too early, has opened it. At the door: check-in is open and the class has not started.
 * In progress: it has started, by Start class pressed, or, for a class with no Start class, by its start
 * passing, and it has not ended. Ended: End class was pressed, or its end passed, and its attendance is not
 * submitted. Submitted: its attendance is submitted. The card orders its groups, chooses each row's button and
 * the bar's primary act, and words its chip by it.
 */
enum TeachingStage: string
{
    /** Check-in has not opened. */
    case Before = 'before';

    /** Check-in is open, and the class has not started. */
    case AtTheDoor = 'door';

    /** The class has started and not ended. */
    case InProgress = 'running';

    /** The class has ended, and its attendance is not submitted. */
    case Ended = 'ended';

    /** Its attendance is submitted. */
    case Submitted = 'submitted';

    /**
     * The stage of a class now.
     *
     * @param  Session  $session  The class.
     * @param  bool  $startOffered  Whether the person's time at the class gives Start class or has it pressed: a timed class.
     * @param  ?\DateTimeImmutable  $startedAt  When Start class was pressed; null for not yet.
     * @param  ?\DateTimeImmutable  $endedAt  When End class was pressed; null for not yet.
     * @param  \DateTimeImmutable  $now  Now.
     * @param  bool  $arrived  Whether anyone on the roster has arrived or is checked in.
     */
    public static function of(Session $session, bool $startOffered, ?\DateTimeImmutable $startedAt, ?\DateTimeImmutable $endedAt, \DateTimeImmutable $now, bool $arrived = false): self
    {
        return match (true) {
            $session->attendanceSubmittedAt !== null => self::Submitted,
            $endedAt !== null || $session->endsAt <= $now => self::Ended,
            $startedAt !== null || (! $startOffered && $session->startsAt <= $now) => self::InProgress,
            $arrived || ($session->checkInOpensAt ?? $session->startsAt) <= $now => self::AtTheDoor,
            default => self::Before,
        };
    }

    /**
     * The words of the card's chip: "Starts in 2 days", "Check-in open · starts in 25 min", "In progress · started
     * 2:03", "Ended 4:02 · attendance due", "Attendance submitted"; "Canceled" for a canceled class.
     *
     * @param  Session  $session  The class.
     * @param  ?\DateTimeImmutable  $startedAt  When Start class was pressed; null for not yet.
     * @param  ?\DateTimeImmutable  $endedAt  When End class was pressed; null for not yet.
     * @param  \DateTimeImmutable  $now  Now.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    public function words(Session $session, ?\DateTimeImmutable $startedAt, ?\DateTimeImmutable $endedAt, \DateTimeImmutable $now, \DateTimeZone $zone): string
    {
        if ($session->cancellation !== null) {
            return 'Canceled';
        }

        return match ($this) {
            self::Before => 'Starts '.self::until($session->startsAt, $now, $zone),
            self::AtTheDoor => 'Check-in open · '.($session->startsAt > $now ? 'starts '.self::until($session->startsAt, $now, $zone) : 'starts '.$session->startsAt->setTimezone($zone)->format('g:i')),
            self::InProgress => 'In progress · started '.($startedAt ?? $session->startsAt)->setTimezone($zone)->format('g:i'),
            self::Ended => 'Ended '.($endedAt ?? $session->endsAt)->setTimezone($zone)->format('g:i').' · attendance due',
            self::Submitted => 'Attendance submitted',
        };
    }

    /**
     * How long until a moment, in the words of the chip: "in 25 min", "in 3 hours", "tomorrow", "in 2 days".
     *
     * @param  \DateTimeImmutable  $at  The moment, in the future.
     * @param  \DateTimeImmutable  $now  Now.
     * @param  \DateTimeZone  $zone  The organization's time zone, whose days are counted.
     */
    private static function until(\DateTimeImmutable $at, \DateTimeImmutable $now, \DateTimeZone $zone): string
    {
        $days = (int) (new \DateTimeImmutable($now->setTimezone($zone)->format('Y-m-d')))->diff(new \DateTimeImmutable($at->setTimezone($zone)->format('Y-m-d')))->format('%r%a');
        $minutes = max(1, intdiv($at->getTimestamp() - $now->getTimestamp() + 59, 60));

        return match (true) {
            $days > 1 => 'in '.$days.' days',
            $days === 1 => 'tomorrow',
            $minutes >= 120 => 'in '.intdiv($minutes, 60).' hours',
            $minutes >= 60 => 'in 1 hour',
            default => 'in '.$minutes.' min',
        };
    }
}
