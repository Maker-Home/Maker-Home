<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Pagination\Cursor;

/**
 * The shared pager of a list merged from several sources in time order (docs/design.md API-5), as a
 * person's activity is: it owns the cursor, the bound each source is given, the merge and the cut, and
 * the caller keeps what decides which sources are asked and how many items they hold.
 *
 * The order is the moment, newest first, then the source, in the order the sources are given, then each
 * source's own order ({@see MergedBound}). The cursor is the point of the last item given: its moment to
 * the microsecond, its source and its key, sealed as every cursor is. Each source is asked for one item
 * more than the limit, from where the point stands in that source's terms, and the items are merged and
 * cut: one small read for each source, and two pages neither repeat nor skip an item.
 *
 * The cursor's parts begin with an underscore, as the framework's own does, so none is a column's name
 * and no other list's cursor is read as this one's.
 */
final readonly class MergedPager
{
    /** How a moment is written into the cursor: with its microseconds and its offset. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /** The names of the cursor's three parts. */
    private const array CURSOR_PARTS = ['_at', '_source', '_key'];

    /**
     * @param  CursorPager  $cursors  Seals and opens the cursor.
     */
    public function __construct(private CursorPager $cursors) {}

    /**
     * One page of the merged list.
     *
     * @template TItem
     *
     * @param  array<string, \Closure(MergedBound, int): list<TItem>>  $sources  Each source by its name, in
     *                                                                           the order of the sources among
     *                                                                           items at one moment: given a
     *                                                                           bound and a limit, it answers
     *                                                                           at most that many items the
     *                                                                           bound lets through, in its
     *                                                                           direction. A source that has
     *                                                                           nothing to give for this call
     *                                                                           is still named, so a cursor
     *                                                                           that points at it is read.
     * @param  PageRequest  $page  The page asked for.
     * @param  \Closure(TItem): \DateTimeImmutable  $momentOf  An item's moment.
     * @param  \Closure(TItem): string  $keyOf  An item's key within its source.
     * @param  ?int  $count  How many items the sources hold together for this caller, where the caller
     *                       asked for the total; null where it was not counted.
     * @return Page<TItem>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(array $sources, PageRequest $page, \Closure $momentOf, \Closure $keyOf, ?int $count): Page|Refusal
    {
        $ranks = array_flip(array_map(strval(...), array_keys($sources)));
        $point = null;
        if ($page->cursor !== null) {
            $point = $this->open($page->cursor, $ranks);
            if ($point === null) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave out.']);
            }
        }

        $merged = [];
        foreach ($sources as $name => $read) {
            $rank = $ranks[(string) $name];
            $bound = self::boundFor($rank, $point);
            $given = array_values(array_filter($read($bound, $page->limit + 1), static fn (mixed $item): bool => $bound->admitsMoment($momentOf($item))));
            foreach (array_slice($given, 0, $page->limit + 1) as $item) {
                $merged[] = ['at' => $momentOf($item), 'rank' => $rank, 'source' => (string) $name, 'item' => $item];
            }
        }
        // Stable, so the items of one source at one moment keep that source's own order.
        usort($merged, static fn (array $one, array $other): int => [$other['at'], $one['rank']] <=> [$one['at'], $other['rank']]);
        $more = count($merged) > $page->limit;
        $merged = array_slice($merged, 0, $page->limit);
        $last = $merged === [] ? null : $merged[count($merged) - 1];

        return Page::counted(
            array_column($merged, 'item'),
            $more && $last !== null ? $this->seal($last['at'], $last['source'], $keyOf($last['item'])) : null,
            $page,
            $count,
        );
    }

    /**
     * Where a source's items begin, from the point of the last item given.
     *
     * @param  int  $rank  The source's place among the sources.
     * @param  ?array{at: \DateTimeImmutable, rank: int, key: string}  $point  The last item given; null for the first page.
     */
    private static function boundFor(int $rank, ?array $point): MergedBound
    {
        if ($point === null) {
            return MergedBound::newest();
        }

        return match ($rank <=> $point['rank']) {
            -1 => MergedBound::before($point['at']),
            0 => MergedBound::afterLine($point['at'], $point['key']),
            1 => MergedBound::atOrBefore($point['at']),
        };
    }

    /**
     * The cursor that goes on after an item.
     *
     * @param  \DateTimeImmutable  $at  The item's moment.
     * @param  string  $source  The name of its source.
     * @param  string  $key  Its key.
     */
    private function seal(\DateTimeImmutable $at, string $source, string $key): string
    {
        return $this->cursors->seal(new Cursor(['_at' => $at->format(self::MOMENT_FORMAT), '_source' => $source, '_key' => $key]));
    }

    /**
     * The point a cursor holds, when this list sealed it.
     *
     * @param  string  $sealed  The cursor as sent.
     * @param  array<string, int>  $ranks  Each source's place, by its name.
     * @return ?array{at: \DateTimeImmutable, rank: int, key: string} Null for a cursor not sealed here,
     *                                                                changed, sealed for another list, or
     *                                                                naming a source this list does not have.
     */
    private function open(string $sealed, array $ranks): ?array
    {
        $cursor = $this->cursors->open($sealed);
        if ($cursor === null || ! $cursor->pointsToNextItems()) {
            return null;
        }
        $parameters = $cursor->toArray();
        unset($parameters['_pointsToNextItems']);
        if (array_keys($parameters) !== self::CURSOR_PARTS || ! is_string($parameters['_at']) || ! is_string($parameters['_source']) || ! is_string($parameters['_key'])) {
            return null;
        }
        $at = \DateTimeImmutable::createFromFormat(self::MOMENT_FORMAT, $parameters['_at']);
        if ($at === false || ! isset($ranks[$parameters['_source']]) || $parameters['_key'] === '') {
            return null;
        }

        return ['at' => CarbonImmutable::instance($at)->utc()->toDateTimeImmutable(), 'rank' => $ranks[$parameters['_source']], 'key' => $parameters['_key']];
    }
}
