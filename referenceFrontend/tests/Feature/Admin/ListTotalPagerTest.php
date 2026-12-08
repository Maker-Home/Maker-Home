<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\EventCategoryHeading;
use App\ApiClient\EventCategoryHeadingList;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * The pager says the list's total beside its links (docs/design.md ADM-1, <x-admin.pager>): "142 total"
 * with the links; the total alone where the list fits on one page; the number and a plus where the count
 * stopped at its ceiling; the links alone where the answer carries no total; nothing of an empty
 * list, whose own empty state says so; and "Previous page" between "First page" and "Next page", a link
 * back where the list answers a cursor for the page before and disabled where it does not, as "First page"
 * is on a page whose answer has no page before, however it was reached.
 */
final class ListTotalPagerTest extends TestCase
{
    public function test_the_total_stands_beside_the_links_in_one_row(): void
    {
        $pager = $this->pager(self::list(2, 142, false), 'next="/list?cursor=n"');

        $this->assertStringContainsString('class="mh-pager d-flex flex-wrap justify-content-end align-items-center gap-2"', $pager);
        $this->assertMatchesRegularExpression('#data-testid="listTotal">142 total</span>\s*<nav aria-label="Pages of the list" data-testid="cursorPages">#', $pager);
        $this->assertStringContainsString('href="/list?cursor=n"', $pager);
    }

    public function test_a_list_of_one_page_says_its_total_alone(): void
    {
        $pager = $this->pager(self::list(1, 1, false), '');

        $this->assertStringContainsString('data-testid="listTotal">1 total</span>', $pager);
        $this->assertStringNotContainsString('cursorPages', $pager, 'One page has no links.');
    }

    public function test_a_count_stopped_at_its_ceiling_says_the_number_and_a_plus(): void
    {
        $this->assertStringContainsString('>10,000+ total<', $this->pager(self::list(2, 10000, true), 'next="/list?cursor=n"'));
        $this->assertStringContainsString('>1,204 total<', $this->pager(self::list(2, 1204, false), 'next="/list?cursor=n"'));
    }

    public function test_an_answer_with_no_total_draws_its_links_alone_and_an_empty_list_draws_nothing(): void
    {
        $uncounted = $this->pager(self::list(2, null, null), 'next="/list?cursor=n"');
        $empty = $this->pager(self::list(0, 0, false), '');

        $this->assertStringContainsString('data-testid="cursorPages"', $uncounted);
        $this->assertStringNotContainsString('listTotal', $uncounted);
        $this->assertSame('', trim($empty));
    }

    public function test_previous_page_is_a_link_back_where_the_list_answers_a_cursor_and_disabled_where_not(): void
    {
        $back = $this->pager(self::list(2, 142, false, 'p'), 'previous="/list?cursor=p" first="/list" next="/list?cursor=n"');
        $first = $this->pager(self::list(2, 142, false), 'next="/list?cursor=n"');

        $this->assertStringContainsString('<ul class="pagination flex-wrap m-0 justify-content-end">', $back);
        $this->assertMatchesRegularExpression('#>First page</a></li>\s*<li class="page-item"><a class="page-link" href="/list\?cursor=p" rel="prev" data-testid="previousPage">Previous page</a></li>\s*<li class="page-item"><a class="page-link" href="/list\?cursor=n" rel="next"#', $back);
        $this->assertMatchesRegularExpression('#<li class="page-item disabled"><span class="page-link">First page</span></li>\s*<li class="page-item disabled"><span class="page-link">Previous page</span></li>#', $first);
        $this->assertStringNotContainsString('rel="prev"', $first);
    }

    public function test_given_the_lists_cursor_the_pager_makes_the_page_befores_address_from_the_answer_with_the_lists_filters(): void
    {
        $this->app->instance('request', Request::create('/admin/aList', 'GET', ['status' => 'open', 'cursor' => 'c', 'other' => 'x']));
        $pager = $this->pager(self::list(2, 142, false, 'p'), ':cursor="$none" :filters="[\'status\']"');

        $this->assertStringContainsString('href="http://localhost/admin/aList?status=open&amp;cursor=p" rel="prev" data-testid="previousPage"', $pager);
        $this->assertStringContainsString('<li class="page-item disabled"><span class="page-link">Next page</span></li>', $pager);
    }

    public function test_the_first_page_reached_by_going_back_draws_first_page_and_previous_page_disabled(): void
    {
        $this->app->instance('request', Request::create('/admin/aList', 'GET', ['cursor' => 'back']));
        $pager = $this->pager(self::list(2, 142, false), ':cursor="\'n\'"');

        $this->assertMatchesRegularExpression('#<li class="page-item disabled"><span class="page-link">First page</span></li>\s*<li class="page-item disabled"><span class="page-link">Previous page</span></li>#', $pager);
        $this->assertStringContainsString('href="http://localhost/admin/aList?cursor=n" rel="next"', $pager);
    }

    /**
     * The pager drawn for the list, with the attributes given.
     *
     * @param  EventCategoryHeadingList  $list  The list's answer.
     * @param  string  $attributes  The pager's other attributes.
     */
    private function pager(EventCategoryHeadingList $list, string $attributes): string
    {
        return (string) $this->blade('<x-admin.pager :list="$list" '.$attributes.' />', ['list' => $list, 'none' => null]);
    }

    /**
     * A page of the list as the API answers it.
     *
     * @param  int  $shown  How many records the page holds.
     * @param  ?int  $totalSize  The answer's total; null where it carries none.
     * @param  ?bool  $totalSizeIsMore  Whether the count stopped at its ceiling.
     * @param  ?string  $previousCursor  The page before's cursor; null on the first page.
     */
    private static function list(int $shown, ?int $totalSize, ?bool $totalSizeIsMore, ?string $previousCursor = null): EventCategoryHeadingList
    {
        $items = [];
        for ($i = 0; $i < $shown; $i++) {
            $items[] = new EventCategoryHeading('c'.$i, '"rbf691e80ac9e5e2d4ef95dad0fcce7fa"', 'Category '.$i, 0);
        }

        return new EventCategoryHeadingList($items, null, $previousCursor, $totalSize, $totalSizeIsMore);
    }
}
