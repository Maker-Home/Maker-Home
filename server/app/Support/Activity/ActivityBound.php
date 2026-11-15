<?php

declare(strict_types=1);

namespace App\Support\Activity;

use App\Support\PublicId;

/**
 * Where one source's lines of a page begin (docs/design.md ADM-2, API-5): the point a page goes on
 * from, said in that source's own terms. A source answers only the lines this bound lets through,
 * newest first.
 *
 * There are four. From the newest, for a first page. Before a moment, every line at it excluded, for a
 * kind that comes before the last line given among lines at one moment. At or before a moment, every
 * line at it included, for a kind that comes after it. And after one of the source's own lines: every
 * line older than that line's moment, and the lines at that moment that come after it in the source's
 * own order.
 */
final readonly class ActivityBound
{
    /**
     * @param  ?\DateTimeImmutable  $moment  The moment the lines are at or before; null for no bound.
     * @param  bool  $momentIncluded  Whether lines at the moment itself are let through: all of them,
     *                                or, with {@see $afterRecordId}, those after that line.
     * @param  ?PublicId  $afterRecordId  The source's own line at the moment that the page goes on after;
     *                                    null where no line of the source is the point.
     */
    private function __construct(
        public ?\DateTimeImmutable $moment,
        public bool $momentIncluded,
        public ?PublicId $afterRecordId,
    ) {}

    /**
     * Every line, from the newest.
     */
    public static function newest(): self
    {
        return new self(null, true, null);
    }

    /**
     * The lines older than a moment, none at it.
     *
     * @param  \DateTimeImmutable  $moment  The moment.
     */
    public static function before(\DateTimeImmutable $moment): self
    {
        return new self($moment, false, null);
    }

    /**
     * The lines at a moment or older, every one at it.
     *
     * @param  \DateTimeImmutable  $moment  The moment.
     */
    public static function atOrBefore(\DateTimeImmutable $moment): self
    {
        return new self($moment, true, null);
    }

    /**
     * The lines after one of the source's own: older than its moment, or at its moment and after it in
     * the source's own order.
     *
     * @param  \DateTimeImmutable  $moment  The line's moment.
     * @param  PublicId  $recordId  The line's record.
     */
    public static function afterLine(\DateTimeImmutable $moment, PublicId $recordId): self
    {
        return new self($moment, true, $recordId);
    }

    /**
     * Whether a line at this moment may be let through, by its moment alone: after a line, one at its
     * moment may be, and only the source knows which.
     *
     * @param  \DateTimeImmutable  $at  The line's moment.
     */
    public function admitsMoment(\DateTimeImmutable $at): bool
    {
        if ($this->moment === null) {
            return true;
        }

        return $this->momentIncluded ? $at <= $this->moment : $at < $this->moment;
    }
}
