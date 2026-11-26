<?php

declare(strict_types=1);

namespace App\Support\JobQueue;

use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\Cursor;

/**
 * Pages one list made of sections in a fixed order, each a query or a list in memory, by one cursor
 * (docs/design.md API-5, SEC-48): the built-in jobs then the rows a person scheduled; the failed items
 * then those in the queue.
 *
 * The cursor names the section and the place in it: a query's own cursor, or an offset into a list, and
 * is sealed by {@see CursorPager} as every cursor is, so it never carries a row key in the clear. Each
 * query must be ordered by columns that make the order total, the last of them unique.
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
     * @return Page<mixed>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(array $sections, PageRequest $page): Page|Refusal
    {
        $section = 0;
        $place = null;
        if ($page->cursor !== null) {
            $opened = $this->open($page->cursor, count($sections));
            if ($opened === null) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave out.']);
            }
            [$section, $place] = $opened;
        }
        // Counted before a page is read: Laravel's paging adds the cursor's condition to a query itself.
        $total = $page->returnTotalSize ? $this->total($sections) : null;
        $items = [];
        $next = null;
        for (; $section < count($sections); $section++, $place = null) {
            $remaining = $page->limit - count($items);
            if ($remaining === 0) {
                $next = [$section, null];

                break;
            }
            $source = $sections[$section];
            if (is_array($source)) {
                $offset = is_int($place) ? $place : 0;
                $taken = array_slice($source, $offset, $remaining);
                $items = [...$items, ...$taken];
                if ($offset + count($taken) < count($source)) {
                    $next = [$section, $offset + count($taken)];

                    break;
                }

                continue;
            }
            $paginator = $source->cursorPaginate($remaining, ['*'], 'cursor', is_string($place) ? Cursor::fromEncoded($place) : null);
            $items = [...$items, ...array_values($paginator->items())];
            $nextCursor = $paginator->nextCursor();
            if ($nextCursor !== null) {
                $next = [$section, $nextCursor->encode()];

                break;
            }
        }

        return Page::counted($items, $next === null ? null : $this->pager->seal(new Cursor(['section' => $next[0], 'place' => $next[1]])), $page, $total);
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
     * The section and the place a cursor names.
     *
     * @param  string  $sealed  The cursor as sent.
     * @param  int  $sections  How many sections the list has.
     * @return ?array{0: int, 1: int|string|null}
     */
    private function open(string $sealed, int $sections): ?array
    {
        $cursor = $this->pager->open($sealed);
        if ($cursor === null) {
            return null;
        }
        $parameters = $cursor->toArray();
        $section = $parameters['section'] ?? null;
        $place = $parameters['place'] ?? null;
        if (! is_int($section) || $section < 0 || $section >= $sections || ! (is_int($place) || is_string($place) || $place === null)) {
            return null;
        }
        if (is_string($place) && Cursor::fromEncoded($place) === null) {
            return null;
        }

        return [$section, $place];
    }
}
