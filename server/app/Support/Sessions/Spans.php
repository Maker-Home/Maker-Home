<?php

declare(strict_types=1);

namespace App\Support\Sessions;

/**
 * The one check of a clash (docs/design.md EVT-25; decision 8 of the plan): whether spans of time that are
 * wanted overlap spans already held, or one another. It is pure, and knows nothing of what is held, so a
 * session in an area and, later, a tool's time are checked the same way (section 22.2).
 */
final class Spans
{
    /**
     * The first clash: a wanted span with a span held, or with a wanted span of another holder, that shares
     * a moment with it. Spans that only touch do not clash, and spans of one holder never clash with each
     * other.
     *
     * @param  list<TimeSpan>  $wanted  The spans wanted, each with its holder.
     * @param  list<TimeSpan>  $held  The spans held already.
     * @return ?array{0: TimeSpan, 1: TimeSpan} The wanted span and the one it clashes with; null for none.
     */
    public static function firstClash(array $wanted, array $held): ?array
    {
        usort($wanted, static fn (TimeSpan $a, TimeSpan $b): int => $a->start <=> $b->start);
        foreach ($wanted as $index => $span) {
            foreach ($held as $other) {
                if ($span->overlaps($other)) {
                    return [$span, $other];
                }
            }
            for ($later = $index + 1; $later < count($wanted); $later++) {
                if ($wanted[$later]->holder !== $span->holder && $span->overlaps($wanted[$later])) {
                    return [$wanted[$later], $span];
                }
            }
        }

        return null;
    }
}
