<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\EventCategoryHeading;
use App\ApiClient\EventCategoryHeadingList;
use Tests\TestCase;

/**
 * The pager says the list's total beside its links (docs/design.md ADM-1, <x-admin.pager>): "142 total"
 * with the links; the total alone where the list fits on one page; the number and a plus where the count
 * stopped at its ceiling; the links alone where the answer carries no total; and nothing of an empty
 * list, whose own empty state says so.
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

    /**
     * The pager drawn for the list, with the attributes given.
     *
     * @param  EventCategoryHeadingList  $list  The list's answer.
     * @param  string  $attributes  The pager's other attributes.
     */
    private function pager(EventCategoryHeadingList $list, string $attributes): string
    {
        return (string) $this->blade('<x-admin.pager :list="$list" '.$attributes.' />', ['list' => $list]);
    }

    /**
     * A page of the list as the API answers it.
     *
     * @param  int  $shown  How many records the page holds.
     * @param  ?int  $totalSize  The answer's total; null where it carries none.
     * @param  ?bool  $totalSizeIsMore  Whether the count stopped at its ceiling.
     */
    private static function list(int $shown, ?int $totalSize, ?bool $totalSizeIsMore): EventCategoryHeadingList
    {
        $items = [];
        for ($i = 0; $i < $shown; $i++) {
            $items[] = new EventCategoryHeading('c'.$i, '"rbf691e80ac9e5e2d4ef95dad0fcce7fa"', 'Category '.$i);
        }

        return new EventCategoryHeadingList($items, null, $totalSize, $totalSizeIsMore);
    }
}
