<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Search;

use App\ApiClient\MarkedText;
use App\ApiClient\SearchGroup;
use App\ApiClient\SearchGroupResults;
use App\ApiClient\SearchResult;
use App\ApiClient\SearchResultList;
use App\Support\Search\ResultsGroup;
use PHPUnit\Framework\TestCase;

/**
 * A group as the results page draws it: past lines last, cut to the group's own limit, and whether it
 * has more than it draws, which "See all" leads to.
 */
final class ResultsGroupTest extends TestCase
{
    /**
     * A line with a title alone.
     *
     * @param  string  $title  Its title, which is its id too.
     * @param  bool  $past  Whether it is past.
     */
    private static function line(string $title, bool $past = false): SearchResult
    {
        return new SearchResult($title, '"r92f1b66cbbe5de0d673b1d5be84238b1"', new MarkedText($title, []), null, $past);
    }

    /**
     * The titles of a group's lines, in the order drawn.
     *
     * @param  ResultsGroup  $group  The group.
     * @return list<string>
     */
    private static function titles(ResultsGroup $group): array
    {
        return array_map(static fn (SearchResult $line): string => $line->title->text, $group->lines);
    }

    public function test_people_draw_eight_events_and_invoices_five_and_every_other_group_three(): void
    {
        $this->assertSame(8, ResultsGroup::limitOf(SearchGroup::People));
        $this->assertSame(5, ResultsGroup::limitOf(SearchGroup::Sessions));
        $this->assertSame(5, ResultsGroup::limitOf(SearchGroup::Invoices));
        foreach (SearchGroup::cases() as $group) {
            if (! in_array($group, [SearchGroup::People, SearchGroup::Sessions, SearchGroup::Invoices], true)) {
                $this->assertSame(3, ResultsGroup::limitOf($group), $group->value);
            }
        }
        $this->assertSame(8, ResultsGroup::ASKED, 'The page asks for as many lines as the most any group draws.');
    }

    public function test_past_lines_go_after_the_others_each_part_in_the_servers_order_before_the_cut(): void
    {
        $found = new SearchGroupResults('"rf8bdb97826dd75860ebdcf86e6f48eec"', SearchGroup::Plans, new SearchResultList([
            self::line('old one', true), self::line('new one'), self::line('old two', true), self::line('new two'),
        ], null, null, null, null));

        $group = ResultsGroup::from($found);

        $this->assertNotNull($group);
        $this->assertSame(['new one', 'new two', 'old one'], self::titles($group));
        $this->assertTrue($group->more, 'A line cut off is more.');
    }

    public function test_a_group_has_more_where_the_server_gave_a_cursor_or_more_lines_than_it_draws(): void
    {
        $three = [self::line('a'), self::line('b'), self::line('c')];

        $whole = ResultsGroup::from(new SearchGroupResults('"r12f946c71f7ee30049242bf04d57e1bd"', SearchGroup::Payments, new SearchResultList($three, null, null, null, null)));
        $further = ResultsGroup::from(new SearchGroupResults('"r12f946c71f7ee30049242bf04d57e1bd"', SearchGroup::Payments, new SearchResultList($three, 'next', null, null, null)));

        $this->assertNotNull($whole);
        $this->assertNotNull($further);
        $this->assertFalse($whole->more);
        $this->assertSame(['a', 'b', 'c'], self::titles($whole));
        $this->assertTrue($further->more);
    }

    public function test_a_group_this_frontend_does_not_know_or_with_no_lines_is_not_drawn(): void
    {
        $this->assertNull(ResultsGroup::from(new SearchGroupResults('"r7f517416f66a52af15971f379010ae26"', 'somethingNew', new SearchResultList([self::line('a')], null, null, null, null))));
        $this->assertNull(ResultsGroup::from(new SearchGroupResults('"r12f946c71f7ee30049242bf04d57e1bd"', SearchGroup::Payments, new SearchResultList([], null, null, null, null))));
    }

    public function test_see_all_names_the_group_in_its_own_words(): void
    {
        $this->assertSame('See all people', (new ResultsGroup(SearchGroup::People, [], true))->seeAll());
    }
}
