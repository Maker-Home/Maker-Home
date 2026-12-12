<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\Cursor;

/**
 * Pages one list made of sections in a fixed order, each a query or a list in memory, by one cursor
 * (docs/design.md API-5, SEC-48): the built-in jobs then the rows a person scheduled; the failed items
 * then those waiting on the job queue.
 *
 * A cursor names a section, a place in it and its direction, and is sealed by {@see CursorPager} as every
 * cursor is, so it never carries a row key in the clear. Pointing forward, the page starts at the place:
 * an offset into a list, a query's own cursor, or the section's start. Pointing back, the page ends
 * before the place: an offset into a list, a query's backward cursor, or the section's start, and is
 * filled toward the first section, each earlier section entered from its end. Where fewer items are
 * before it than a page holds, the first page is answered whole in its place. Each query must be ordered
 * by columns that make the order total, the last of them unique.
 *
 * A page's cursor back is null exactly where no section holds an item before the page's first, and its
 * cursor on is null exactly where no section holds an item after its last. A cursor another list sealed is
 * refused as `invalidArgument`.
 *
 * Its total, where the caller asks for it, is the sum of its sections: a query counted as
 * {@see CursorPager::countUpTo()} counts it, a list in memory by its length.
 */
final readonly class SectionPager
{
    /**
     * @param  CursorPager  $pager  Seals and opens the cursor.
     */
    public function __construct(private CursorPager $pager) {}

    /**
     * One page.
     *
     * @param  list<EloquentBuilder<covariant Model>|QueryBuilder|list<mixed>>  $sections  The sections, in order.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<mixed>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(array $sections, PageRequest $page): Page|Refusal
    {
        $opened = null;
        if ($page->cursor !== null) {
            $opened = $this->open($page->cursor, count($sections));
            if ($opened === null) {
                return StandardRefusals::invalidArgument(['cursor' => 'This is not a cursor this list gave out.']);
            }
        }
        // Counted before a page is read: Laravel's paging adds the cursor's condition to a query itself.
        $total = $page->returnTotalSize ? $this->total($sections) : null;
        try {
            return $this->read($sections, $opened, $page, $total);
        } catch (\UnexpectedValueException) {
            // Laravel's answer to a cursor that lacks a column a section is ordered by: one another list sealed.
            return StandardRefusals::invalidArgument(['cursor' => 'This is not a cursor this list gave out.']);
        }
    }

    /**
     * The page a cursor names, or the first page.
     *
     * @param  list<EloquentBuilder<covariant Model>|QueryBuilder|list<mixed>>  $sections  The sections, in order.
     * @param  ?array{0: int, 1: int|string|null, 2: bool}  $opened  The section, the place and the direction the cursor names; null for the first page.
     * @param  PageRequest  $page  The page asked for.
     * @param  ?int  $total  The list's total, where it was asked.
     * @return Page<mixed>
     *
     * @throws \UnexpectedValueException Laravel's, for a query's cursor that lacks a column the section is ordered by.
     */
    private function read(array $sections, ?array $opened, PageRequest $page, ?int $total): Page
    {
        if ($opened !== null && ! $opened[2]) {
            $before = $this->before($sections, $opened[0], $opened[1], $page->limit);
            if ($before !== null) {
                $last = $before[count($before) - 1];

                return Page::counted(array_column($before, 'item'), $this->seal($this->after($sections, $last), true), $this->previous($sections, $before[0]), $page, $total);
            }
            // Fewer items are before the cursor than a page holds: the first page is answered whole.
            $opened = null;
        }
        [$section, $place] = $opened === null ? [0, null] : [$opened[0], $opened[1]];
        $entries = [];
        $next = null;
        for (; $section < count($sections); $section++, $place = null) {
            $remaining = $page->limit - count($entries);
            if ($remaining === 0) {
                // The page fills at a section's end: a page after it only where a later section holds an item.
                $next = $this->holds($sections, $section, count($sections)) ? [$section, null] : null;

                break;
            }
            $source = $sections[$section];
            if (is_array($source)) {
                $offset = is_int($place) ? $place : 0;
                foreach (array_slice($source, $offset, $remaining) as $index => $item) {
                    $entries[] = ['item' => $item, 'section' => $section, 'offset' => $offset + $index, 'first' => $offset + $index === 0];
                }
                $reached = min($offset + $remaining, count($source));
                if ($reached < count($source)) {
                    $next = [$section, $reached];

                    break;
                }

                continue;
            }
            $paginator = (clone $source)->cursorPaginate($remaining, ['*'], 'cursor', is_string($place) ? Cursor::fromEncoded($place) : null);
            $rows = array_values($paginator->items());
            foreach ($rows as $index => $row) {
                $entries[] = ['item' => $row, 'section' => $section, 'offset' => null, 'first' => $place === null && $index === 0];
            }
            if ($paginator->nextCursor() !== null && $rows !== []) {
                $next = [$section, $this->pager->cursorFor($source, $rows[count($rows) - 1], true)->encode()];

                break;
            }
        }
        $previous = $opened === null || $entries === [] ? null : $this->previous($sections, $entries[0]);

        return Page::counted(array_column($entries, 'item'), $next === null ? null : $this->seal($next, true), $previous, $page, $total);
    }

    /**
     * The items just before a place, as many as a page holds, read toward the first section: the place's
     * own section up to the place, then each earlier section from its end. Every query is read on a copy,
     * so the sections are left as given.
     *
     * @param  list<EloquentBuilder<covariant Model>|QueryBuilder|list<mixed>>  $sections  The sections.
     * @param  int  $section  The section the place is in.
     * @param  int|string|null  $place  An offset into a list, a query's backward cursor, or null for the section's start.
     * @param  int  $limit  How many items a page holds.
     * @return ?list<array{item: mixed, section: int, offset: ?int, first: bool}> In the list's order; null
     *                                                                            where fewer are before the place.
     */
    private function before(array $sections, int $section, int|string|null $place, int $limit): ?array
    {
        $entries = [];
        for ($at = $section; $at >= 0 && count($entries) < $limit; $at--) {
            $remaining = $limit - count($entries);
            $source = $sections[$at];
            $chunk = [];
            if (is_array($source)) {
                $end = $at === $section ? (is_int($place) ? min($place, count($source)) : 0) : count($source);
                $from = max(0, $end - $remaining);
                foreach (array_slice($source, $from, $end - $from) as $index => $item) {
                    $chunk[] = ['item' => $item, 'section' => $at, 'offset' => $from + $index, 'first' => $from + $index === 0];
                }
            } elseif ($at === $section && is_string($place)) {
                $paginator = (clone $source)->cursorPaginate($remaining, ['*'], 'cursor', Cursor::fromEncoded($place));
                $rows = array_values($paginator->items());
                $startsSection = $paginator->previousCursor() === null;
                foreach ($rows as $index => $row) {
                    $chunk[] = ['item' => $row, 'section' => $at, 'offset' => null, 'first' => $startsSection && $index === 0];
                }
            } elseif ($at !== $section) {
                // Entered from its end: read in the opposite order, one more than wanted, to know whether the section starts here.
                $rows = array_reverse($this->pager->reversed(clone $source)->limit($remaining + 1)->get()->all());
                $startsSection = count($rows) <= $remaining;
                $rows = array_slice($rows, -$remaining);
                foreach ($rows as $index => $row) {
                    $chunk[] = ['item' => $row, 'section' => $at, 'offset' => null, 'first' => $startsSection && $index === 0];
                }
            }
            $entries = [...$chunk, ...$entries];
        }

        return count($entries) < $limit ? null : $entries;
    }

    /**
     * The place just after an item, for the cursor of the page after it.
     *
     * @param  list<EloquentBuilder<covariant Model>|QueryBuilder|list<mixed>>  $sections  The sections.
     * @param  array{item: mixed, section: int, offset: ?int, first: bool}  $entry  The item.
     * @return array{0: int, 1: int|string|null}
     */
    private function after(array $sections, array $entry): array
    {
        $source = $sections[$entry['section']];
        if (is_array($source)) {
            return [$entry['section'], (int) $entry['offset'] + 1];
        }
        $row = $entry['item'];

        return [$entry['section'], $row instanceof Model || $row instanceof \stdClass ? $this->pager->cursorFor($source, $row, true)->encode() : null];
    }

    /**
     * The cursor of the page before a page, from the page's first item: null where no section holds an
     * item before it.
     *
     * @param  list<EloquentBuilder<covariant Model>|QueryBuilder|list<mixed>>  $sections  The sections.
     * @param  array{item: mixed, section: int, offset: ?int, first: bool}  $entry  The page's first item.
     */
    private function previous(array $sections, array $entry): ?string
    {
        $section = $entry['section'];
        if ($entry['first']) {
            return $this->holds($sections, 0, $section) ? $this->seal([$section, null], false) : null;
        }
        $source = $sections[$section];
        if (is_array($source)) {
            return $this->seal([$section, $entry['offset']], false);
        }
        $row = $entry['item'];

        return $row instanceof Model || $row instanceof \stdClass ? $this->seal([$section, $this->pager->cursorFor($source, $row, false)->encode()], false) : null;
    }

    /**
     * Whether any section of a run holds an item, each query asked on a copy.
     *
     * @param  list<EloquentBuilder<covariant Model>|QueryBuilder|list<mixed>>  $sections  The sections.
     * @param  int  $from  The run's first section.
     * @param  int  $to  The section just after the run.
     */
    private function holds(array $sections, int $from, int $to): bool
    {
        for ($at = $from; $at < $to; $at++) {
            $source = $sections[$at];
            if (is_array($source) ? $source !== [] : (clone $source)->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * A cursor as the caller is given it.
     *
     * @param  array{0: int, 1: int|string|null}  $place  The section and the place in it.
     * @param  bool  $pointsToNext  True for the page after the place, false for the page before it.
     */
    private function seal(array $place, bool $pointsToNext): string
    {
        return $this->pager->seal(new Cursor(['_section' => $place[0], '_place' => $place[1]], $pointsToNext));
    }

    /**
     * How many items every section holds together, each query counted to one past the count's limit.
     *
     * @param  list<EloquentBuilder<covariant Model>|QueryBuilder|list<mixed>>  $sections  The sections.
     * @return ?int Null where the database stopped one of the counts for its time.
     */
    private function total(array $sections): ?int
    {
        $total = 0;
        foreach ($sections as $source) {
            $counted = is_array($source) ? count($source) : $this->pager->countUpTo($source);
            if ($counted === null) {
                return null;
            }
            $total += $counted;
        }

        return $total;
    }

    /**
     * The section, the place and the direction a cursor names.
     *
     * @param  string  $sealed  The cursor as sent.
     * @param  int  $sections  How many sections the list has.
     * @return ?array{0: int, 1: int|string|null, 2: bool} The section, the place, and true where it points forward.
     */
    private function open(string $sealed, int $sections): ?array
    {
        $cursor = $this->pager->open($sealed);
        if ($cursor === null) {
            return null;
        }
        $parameters = $cursor->toArray();
        $section = $parameters['_section'] ?? null;
        $place = $parameters['_place'] ?? null;
        if (! is_int($section) || $section < 0 || $section >= $sections || ! (is_int($place) || is_string($place) || $place === null)) {
            return null;
        }
        if (is_int($place) && $place < 0) {
            return null;
        }
        if (is_string($place)) {
            $inner = Cursor::fromEncoded($place);
            if ($inner === null || $inner->pointsToNextItems() !== $cursor->pointsToNextItems()) {
                return null;
            }
        }

        return [$section, $place, $cursor->pointsToNextItems()];
    }
}
