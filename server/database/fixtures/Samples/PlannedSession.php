<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

/**
 * One session of the sample set as {@see SessionPlan} plans it: its row, its place in the row, its start and
 * end and, where it is moved, its start and end after the move. Every moment is in UTC.
 */
final readonly class PlannedSession
{
    /**
     * @param  string  $row  The key of its row in {@see SampleSetWords::SESSIONS}.
     * @param  int  $step  Its place in the row: weeks from the row's anchor, or months for a row that
     *                     repeats on the last such weekday of each month.
     * @param  array{0: \DateTimeImmutable, 1: \DateTimeImmutable}  $span  Its start and end.
     * @param  ?array{0: \DateTimeImmutable, 1: \DateTimeImmutable}  $movedSpan  Its start and end once moved; null where it is not.
     */
    public function __construct(
        public string $row,
        public int $step,
        public array $span,
        public ?array $movedSpan = null,
    ) {}

    /**
     * Its start, before any move.
     */
    public function start(): \DateTimeImmutable
    {
        return $this->span[0];
    }

    /**
     * Its end, after a move where it is moved.
     */
    public function end(): \DateTimeImmutable
    {
        return ($this->movedSpan ?? $this->span)[1];
    }

    /**
     * The same session a whole number of weeks later.
     *
     * @param  int  $weeks  How many weeks.
     */
    public function shifted(int $weeks): self
    {
        return new self($this->row, $this->step, self::later($this->span, $weeks), $this->movedSpan === null ? null : self::later($this->movedSpan, $weeks));
    }

    /**
     * A start and end a whole number of weeks later, each at its time of day.
     *
     * @param  array{0: \DateTimeImmutable, 1: \DateTimeImmutable}  $span  The start and end.
     * @param  int  $weeks  How many weeks.
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}
     */
    private static function later(array $span, int $weeks): array
    {
        return [$span[0]->modify("+{$weeks} weeks"), $span[1]->modify("+{$weeks} weeks")];
    }
}
