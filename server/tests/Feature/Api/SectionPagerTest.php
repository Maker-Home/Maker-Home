<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\SectionPager;
use Illuminate\Database\Eloquent\Model;
use Tests\Support\Api\ListedRows;
use Tests\TestCase;

/**
 * A list of sections pages forward and back (docs/design.md API-5): two lists in memory with a query
 * between them, the query a list of values written in the statement.
 */
final class SectionPagerTest extends TestCase
{
    /** A moment the query's rows share. */
    private const string AT = '2001-02-03 04:05:06.5+00';

    public function test_sections_go_back_across_an_edge_and_from_a_page_that_starts_at_a_section_s_start(): void
    {
        // Two before, three in the query, three after: pages a1 a2 | q1 q2 | q3 b1 | b2 b3.
        $read = fn (?string $cursor): Page => $this->page([['a1', 'a2'], ['q1', 'q2', 'q3'], ['b1', 'b2', 'b3']], $cursor, true);
        $forward = [];
        $cursor = null;
        $previous = null;
        do {
            $page = $read($cursor);
            $this->assertSame($forward === [], $page->previousCursor === null, 'Only the first page has no page before it.');
            $forward[] = self::names($page);
            $previous = $page->previousCursor;
            $cursor = $page->nextCursor;
        } while ($cursor !== null);
        $back = [];
        while ($previous !== null) {
            $page = $read($previous);
            $this->assertSame(8, $page->totalSize, 'The total is the same whichever way a page was reached.');
            $back[] = self::names($page);
            $previous = $page->previousCursor;
        }

        $this->assertSame([['a1', 'a2'], ['q1', 'q2'], ['q3', 'b1'], ['b2', 'b3']], $forward);
        $this->assertSame([['q3', 'b1'], ['q1', 'q2'], ['a1', 'a2']], $back, 'Across the edge into the query from its end, back by the query\'s own cursor, and from the query\'s start into the list before it.');
    }

    public function test_an_item_added_ahead_of_the_first_page_then_back_from_the_second_answers_the_first_page_full(): void
    {
        $first = $this->page([['a1', 'a2'], ['q1', 'q2']], null);
        $second = $this->page([['a1', 'a2'], ['q1', 'q2']], $first->nextCursor);
        $this->assertSame(['q1', 'q2'], self::names($second));

        $back = $this->page([['a0', 'a1', 'a2'], ['q1', 'q2']], $second->previousCursor);
        $this->assertSame(['a1', 'a2'], self::names($back), 'The page before is the two just before the page it came from.');
        $this->assertIsString($back->previousCursor);
        $firstAgain = $this->page([['a0', 'a1', 'a2'], ['q1', 'q2']], $back->previousCursor);

        $this->assertSame([['a0', 'a1'], null], [self::names($firstAgain), $firstAgain->previousCursor], 'One item is before it, so the first page is answered whole.');
    }

    public function test_a_page_back_at_the_query_s_start_with_nothing_before_it_has_no_page_before(): void
    {
        $first = $this->page([[], ['q1', 'q2', 'q3']], null);
        $second = $this->page([[], ['q1', 'q2', 'q3']], $first->nextCursor);

        $this->assertSame(['q3'], self::names($second));
        $back = $this->page([[], ['q1', 'q2', 'q3']], $second->previousCursor);
        $this->assertSame([['q1', 'q2'], null], [self::names($back), $back->previousCursor]);
    }

    /**
     * One page of a list of three or two sections: a list, a query of the names given, and a list.
     *
     * @param  list<list<string>>  $sections  The names of each section; the second is the query's.
     * @param  ?string  $cursor  The cursor sent.
     * @param  bool  $counted  Whether the total is asked.
     * @return Page<mixed>
     */
    private function page(array $sections, ?string $cursor, bool $counted = false): Page
    {
        $rows = [];
        foreach ($sections[1] as $index => $name) {
            $rows[] = [$index + 1, self::AT, $name];
        }
        $built = [$sections[0], ListedRows::query($rows)->orderBy('id')];
        if (isset($sections[2])) {
            $built[] = $sections[2];
        }
        $page = $this->app->make(SectionPager::class)->page($built, new PageRequest($cursor, 2, $counted));
        $this->assertInstanceOf(Page::class, $page);

        return $page;
    }

    /**
     * What names each item of a page.
     *
     * @param  Page<mixed>  $page  The page.
     * @return list<string>
     */
    private static function names(Page $page): array
    {
        return array_map(static fn (mixed $item): string => $item instanceof Model ? (string) $item->getAttribute('name') : (string) $item, $page->items);
    }
}
