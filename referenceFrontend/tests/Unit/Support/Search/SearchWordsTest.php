<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Search;

use App\ApiClient\SearchGroup;
use App\Enums\SearchArea;
use App\Support\Search\GoToLine;
use App\Support\Search\SearchGroupWords;
use App\Support\Search\TypedWords;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * The words of search: what was typed and whether it is enough to ask about, which menu entries words
 * match for "Go to", each group's heading and the word of a past line, and what each area asks for.
 */
final class SearchWordsTest extends TestCase
{
    public function test_the_words_typed_are_read_trimmed_from_the_field_search(): void
    {
        $this->assertSame('open night', TypedWords::from(Request::create('/admin/search', 'GET', ['search' => '  open night ']))->text);
        $this->assertTrue(TypedWords::from(Request::create('/admin/search'))->none());
        $this->assertTrue(TypedWords::from(Request::create('/admin/search', 'GET', ['search' => ['open']]))->none(), 'A list is not words.');
    }

    public function test_two_characters_are_enough_to_ask_and_one_is_too_short(): void
    {
        $this->assertTrue((new TypedWords('a'))->tooShort());
        $this->assertFalse((new TypedWords('a'))->askable());
        $this->assertTrue((new TypedWords('ab'))->askable());
        $this->assertTrue((new TypedWords('é1'))->askable(), 'Counted in characters.');
        $this->assertFalse((new TypedWords(''))->tooShort());
        $this->assertFalse((new TypedWords(''))->askable());
    }

    public function test_each_word_typed_must_start_one_of_the_entrys_words_ignoring_case(): void
    {
        $this->assertTrue(GoToLine::matches('plans', 'Plans'));
        $this->assertTrue(GoToLine::matches('PL', 'Plans'));
        $this->assertTrue(GoToLine::matches('mem pl', 'Membership plans'));
        $this->assertTrue(GoToLine::matches('cat', 'Event categories'));
        $this->assertFalse(GoToLine::matches('lans', 'Plans'), 'A word matches from its start.');
        $this->assertFalse(GoToLine::matches('plans roles', 'Plans'), 'Every word typed must match.');
        $this->assertFalse(GoToLine::matches('   ', 'Plans'));
    }

    public function test_every_group_has_a_heading_and_a_word_for_a_past_line(): void
    {
        foreach (SearchGroup::cases() as $group) {
            $this->assertNotSame('', SearchGroupWords::heading($group));
            $this->assertNotSame('', SearchGroupWords::past($group));
        }
        $this->assertSame('Past', SearchGroupWords::past(SearchGroup::Sessions));
        $this->assertSame('Deleted', SearchGroupWords::past(SearchGroup::Programs));
        $this->assertSame('Apps', SearchGroupWords::heading(SearchGroup::Clients), 'The admin menu calls clients apps.');
    }

    public function test_the_admin_asks_for_every_group_and_the_member_for_programs_and_documents_alone(): void
    {
        $this->assertNull(SearchArea::Admin->groupsAsked());
        $this->assertSame('programs,documents', SearchArea::Member->groupsAsked());
        foreach (SearchGroup::cases() as $group) {
            $this->assertTrue(SearchArea::Admin->offers($group));
            $this->assertSame(in_array($group, [SearchGroup::Programs, SearchGroup::Documents], true), SearchArea::Member->offers($group));
        }
        $this->assertSame('portal.search.group', SearchArea::Member->groupRoute());
        $this->assertSame('admin.search.index', SearchArea::Admin->resultsView());
    }

    public function test_a_line_opens_its_records_page_in_the_same_area_and_a_group_with_no_page_opens_none(): void
    {
        $this->assertSame(['admin.people.show', ['personId' => 'p1']], SearchArea::Admin->lineRoute(SearchGroup::People, 'p1'));
        $this->assertSame(['admin.sessions.show', ['sessionId' => 'e1']], SearchArea::Admin->lineRoute(SearchGroup::Sessions, 'e1'));
        $this->assertSame(['public.classes.program', ['programId' => 'p1']], SearchArea::Member->lineRoute(SearchGroup::Programs, 'p1'));
        foreach ([SearchGroup::Invoices, SearchGroup::Payments, SearchGroup::Documents] as $group) {
            $this->assertNull(SearchArea::Admin->lineRoute($group, 'x1'));
        }
        $this->assertNull(SearchArea::Member->lineRoute(SearchGroup::Documents, 'x1'));
    }
}
