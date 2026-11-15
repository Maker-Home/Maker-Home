<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

/**
 * One event of the sample set as {@see EventPlan} plans it: its row, its place in the row, its meetings
 * and, where it is moved, its meetings after the move. Every moment is in UTC.
 */
final readonly class PlannedEvent
{
    /**
     * @param  string  $row  The key of its row in {@see SampleSetWords::EVENTS}.
     * @param  int  $step  Its place in the row: weeks from the row's anchor, or months for a row that
     *                     repeats on the last such weekday of each month.
     * @param  list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}>  $meetings  Each meeting's start and end.
     * @param  ?list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}>  $movedMeetings  Its meetings once
     *                                                                                     moved; null where it is not.
     */
    public function __construct(
        public string $row,
        public int $step,
        public array $meetings,
        public ?array $movedMeetings = null,
    ) {}

    /**
     * Its first meeting's start.
     */
    public function start(): \DateTimeImmutable
    {
        return $this->meetings[0][0];
    }

    /**
     * Its last meeting's end, after a move where it is moved.
     */
    public function end(): \DateTimeImmutable
    {
        $meetings = $this->movedMeetings ?? $this->meetings;

        return $meetings[count($meetings) - 1][1];
    }

    /**
     * The same event a whole number of weeks later.
     *
     * @param  int  $weeks  How many weeks.
     */
    public function shifted(int $weeks): self
    {
        return new self($this->row, $this->step, self::later($this->meetings, $weeks), $this->movedMeetings === null ? null : self::later($this->movedMeetings, $weeks));
    }

    /**
     * Meetings a whole number of weeks later, each at its time of day.
     *
     * @param  list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}>  $meetings  The meetings.
     * @param  int  $weeks  How many weeks.
     * @return list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}>
     */
    private static function later(array $meetings, int $weeks): array
    {
        $later = [];
        foreach ($meetings as [$start, $end]) {
            $later[] = [$start->modify("+{$weeks} weeks"), $end->modify("+{$weeks} weeks")];
        }

        return $later;
    }
}
