<?php

declare(strict_types=1);

namespace App\Support\Access;

use App\Enums\Access\ToolSessionEndReason;
use App\Models\Access\ToolSession;

/**
 * Where a tool session stands at a moment (docs/design.md ACC-9, P6), worked out from its own start and
 * ends and never stored: the one place every reader of a session takes it from. A session is open while no
 * end is heard and the moment is before its limit. Its end is the end heard, or else its limit once that
 * has passed, read as `timeUp` and not reported. Its length is its end, or the moment while it is open,
 * less its start, in whole seconds.
 */
final readonly class ToolSessionState
{
    /**
     * @param  bool  $open  Whether it is open at the moment.
     * @param  ?\DateTimeImmutable  $endedAt  When it ended; null while open.
     * @param  ?ToolSessionEndReason  $endReason  Why it ended; null while open.
     * @param  bool  $endReported  Whether its end was heard; false while open, and where its limit was taken.
     * @param  int  $seconds  How long it ran, or has run so far, in whole seconds.
     */
    public function __construct(
        public bool $open,
        public ?\DateTimeImmutable $endedAt,
        public ?ToolSessionEndReason $endReason,
        public bool $endReported,
        public int $seconds,
    ) {}

    /**
     * Where a session stands at a moment.
     *
     * @param  ToolSession  $session  The session, saved.
     * @param  \DateTimeInterface  $at  The moment.
     */
    public static function of(ToolSession $session, \DateTimeInterface $at): self
    {
        $started = $session->started_at->toDateTimeImmutable();
        $at = \DateTimeImmutable::createFromInterface($at);
        if ($session->ended_at !== null) {
            $ended = $session->ended_at->toDateTimeImmutable();

            return new self(false, $ended, $session->end_reason, true, self::between($started, $ended));
        }
        $limit = $session->ends_by->toDateTimeImmutable();
        if ($at < $limit) {
            return new self(true, null, null, false, self::between($started, $at));
        }

        return new self(false, $limit, ToolSessionEndReason::TimeUp, false, self::between($started, $limit));
    }

    /**
     * The whole seconds from one moment to a later one; 0 where the second is not later.
     *
     * @param  \DateTimeImmutable  $from  The first moment.
     * @param  \DateTimeImmutable  $to  The second moment.
     */
    private static function between(\DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        return max(0, intdiv((int) $to->format('Uv') - (int) $from->format('Uv'), 1000));
    }
}
