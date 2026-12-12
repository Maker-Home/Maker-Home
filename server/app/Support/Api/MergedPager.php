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
 * source's own order ({@see MergedBound}). A cursor is the point of an item: its moment to the
 * microsecond, its source, its key and its direction, sealed as every cursor is. The next page's is the
 * page's last item, and the page before's its first. Each source is asked for one item more than the
 * limit, from where the point stands in that source's terms, toward the older items or, for the page
 * before, toward the newer under a mirror of the bound, and the items are merged and cut: one small read
 * for each source, and two pages neither repeat nor skip an item. Where fewer items are before the point
 * than a page holds, the first page is answered whole in its place.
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
     * @return Page<TItem>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(array $sources, PageRequest $page, \Closure $momentOf, \Closure $keyOf, ?int $count): Page|Refusal
    {
        $ranks = array_flip(array_map(strval(...), array_keys($sources)));
        $point = null;
        if ($page->cursor !== null) {
            $point = $this->open($page->cursor, $ranks);
            if ($point === null) {
                return StandardRefusals::invalidArgument(['cursor' => 'This is not a cursor this list gave out.']);
            }
        }
        if ($point !== null && ! $point['forward']) {
            $before = $this->read($sources, $ranks, $point, $page->limit, $momentOf);
            if (count($before) >= $page->limit) {
                $more = count($before) > $page->limit;
                $merged = array_reverse(array_slice($before, 0, $page->limit));

                return Page::counted(
                    array_column($merged, 'item'),
                    $this->sealAt($merged[count($merged) - 1], $keyOf, true),
                    $more ? $this->sealAt($merged[0], $keyOf, false) : null,
                    $page,
                    $count,
                );
            }
            // Fewer items are before the point than a page holds: the first page is answered whole.
            $point = null;
        }
        $merged = $this->read($sources, $ranks, $point, $page->limit, $momentOf);
        $more = count($merged) > $page->limit;
        $merged = array_slice($merged, 0, $page->limit);

        return Page::counted(
            array_column($merged, 'item'),
            $more && $merged !== [] ? $this->sealAt($merged[count($merged) - 1], $keyOf, true) : null,
            $point !== null && $merged !== [] ? $this->sealAt($merged[0], $keyOf, false) : null,
            $page,
            $count,
        );
    }

    /**
     * Every source's items beyond a point, merged in the point's direction: toward the older items, newest
     * first, from a point that goes forward or from the newest; toward the newer, oldest first, from a
     * point that goes back. At most one more than the limit from each source.
     *
     * @template TItem
     *
     * @param  array<string, \Closure(MergedBound, int): list<TItem>>  $sources  The sources.
     * @param  array<string, int>  $ranks  Each source's place, by its name.
     * @param  ?array{at: \DateTimeImmutable, rank: int, key: string, forward: bool}  $point  The point; null for the first page.
     * @param  int  $limit  How many items a page holds.
     * @param  \Closure(TItem): \DateTimeImmutable  $momentOf  An item's moment.
     * @return list<array{at: \DateTimeImmutable, rank: int, source: string, item: TItem}>
     */
    private function read(array $sources, array $ranks, ?array $point, int $limit, \Closure $momentOf): array
    {
        $merged = [];
        foreach ($sources as $name => $read) {
            $rank = $ranks[(string) $name];
            $bound = self::boundFor($rank, $point);
            $given = array_values(array_filter($read($bound, $limit + 1), static fn (mixed $item): bool => $bound->admitsMoment($momentOf($item))));
            foreach (array_slice($given, 0, $limit + 1) as $item) {
                $merged[] = ['at' => $momentOf($item), 'rank' => $rank, 'source' => (string) $name, 'item' => $item];
            }
        }
        // Stable, so the items of one source at one moment keep that source's own order in the bound's direction.
        if ($point === null || $point['forward']) {
            usort($merged, static fn (array $one, array $other): int => [$other['at'], $one['rank']] <=> [$one['at'], $other['rank']]);
        } else {
            usort($merged, static fn (array $one, array $other): int => [$one['at'], $other['rank']] <=> [$other['at'], $one['rank']]);
        }

        return $merged;
    }

    /**
     * Where a source's items begin, from the point of an item given: toward the older items from a point
     * that goes forward, toward the newer under the bound's mirror from one that goes back.
     *
     * @param  int  $rank  The source's place among the sources.
     * @param  ?array{at: \DateTimeImmutable, rank: int, key: string, forward: bool}  $point  The point; null for the first page.
     */
    private static function boundFor(int $rank, ?array $point): MergedBound
    {
        if ($point === null) {
            return MergedBound::newest();
        }
        if (! $point['forward']) {
            return match ($rank <=> $point['rank']) {
                -1 => MergedBound::atOrAfter($point['at']),
                0 => MergedBound::beforeLine($point['at'], $point['key']),
                1 => MergedBound::after($point['at']),
            };
        }

        return match ($rank <=> $point['rank']) {
            -1 => MergedBound::before($point['at']),
            0 => MergedBound::afterLine($point['at'], $point['key']),
            1 => MergedBound::atOrBefore($point['at']),
        };
    }

    /**
     * The cursor of a merged item.
     *
     * @template TItem
     *
     * @param  array{at: \DateTimeImmutable, rank: int, source: string, item: TItem}  $merged  The item.
     * @param  \Closure(TItem): string  $keyOf  An item's key within its source.
     * @param  bool  $pointsToNext  True for the page after the item, false for the page before it.
     */
    private function sealAt(array $merged, \Closure $keyOf, bool $pointsToNext): string
    {
        return $this->seal($merged['at'], $merged['source'], $keyOf($merged['item']), $pointsToNext);
    }

    /**
     * The cursor of an item: the page after it, or the page before it.
     *
     * @param  \DateTimeImmutable  $at  The item's moment.
     * @param  string  $source  The name of its source.
     * @param  string  $key  Its key.
     * @param  bool  $pointsToNext  True for the page after the item, false for the page before it.
     */
    private function seal(\DateTimeImmutable $at, string $source, string $key, bool $pointsToNext): string
    {
        return $this->cursors->seal(new Cursor(['_at' => $at->format(self::MOMENT_FORMAT), '_source' => $source, '_key' => $key], $pointsToNext));
    }

    /**
     * The point a cursor holds, when this list sealed it.
     *
     * @param  string  $sealed  The cursor as sent.
     * @param  array<string, int>  $ranks  Each source's place, by its name.
     * @return ?array{at: \DateTimeImmutable, rank: int, key: string, forward: bool} Null for a cursor not sealed here,
     *                                                                               changed, sealed for another list, or
     *                                                                               naming a source this list does not have.
     */
    private function open(string $sealed, array $ranks): ?array
    {
        $cursor = $this->cursors->open($sealed);
        if ($cursor === null) {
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

        return ['at' => CarbonImmutable::instance($at)->utc()->toDateTimeImmutable(), 'rank' => $ranks[$parameters['_source']], 'key' => $parameters['_key'], 'forward' => $cursor->pointsToNextItems()];
    }
}
