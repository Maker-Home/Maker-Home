<?php

declare(strict_types=1);

namespace App\Support\Sessions;

/**
 * A session's times as they are to be written (docs/design.md EVT-1, EVT-25): its span, and the areas it books,
 * in the order named. {@see TimeSpan} stays blind to areas (section 22.2); this carries both.
 */
final readonly class SessionTimes
{
    /**
     * @param  TimeSpan  $span  Its start and end, with its holder.
     * @param  list<BookedArea>  $areas  The areas it books; none for a place that holds no area.
     */
    public function __construct(
        public TimeSpan $span,
        public array $areas = [],
    ) {}

    /**
     * The spans some sessions hold in each area they name: each area's part, else the session's span, with the
     * session's holder. An area named twice on one session gives both spans.
     *
     * @param  list<self>  $sessions  The sessions' times.
     * @return array<int, list<TimeSpan>> By the area's row key, in key order.
     */
    public static function wantedByArea(array $sessions): array
    {
        $wanted = [];
        foreach ($sessions as $times) {
            foreach ($times->areas as $area) {
                $wanted[$area->areaKey][] = $area->spanIn($times->span);
            }
        }
        ksort($wanted);

        return $wanted;
    }

    /**
     * The same times moved: its span and each area's part, by one move of a moment, with another holder.
     *
     * @param  \Closure(\DateTimeImmutable): \DateTimeImmutable  $move  Moves one moment.
     * @param  int  $holder  The holder of the moved span.
     */
    public function moved(\Closure $move, int $holder): self
    {
        return new self(new TimeSpan($move($this->span->start), $move($this->span->end), $holder), array_map(static fn (BookedArea $area): BookedArea => $area->moved($move), $this->areas));
    }

    /**
     * Whether it is the same span and names the same areas for the same parts, in the same order, as another.
     *
     * @param  self  $other  The other.
     */
    public function sameAs(self $other): bool
    {
        if ($this->span->start != $other->span->start || $this->span->end != $other->span->end || count($this->areas) !== count($other->areas)) {
            return false;
        }
        foreach ($this->areas as $index => $area) {
            if (! $area->sameAs($other->areas[$index])) {
                return false;
            }
        }

        return true;
    }
}
