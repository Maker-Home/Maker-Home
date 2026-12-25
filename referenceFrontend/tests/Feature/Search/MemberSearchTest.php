<?php

declare(strict_types=1);

namespace Tests\Feature\Search;

use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * Search in the member's area, with the client faked: the box in the member's header, a search that asks for the
 * member's groups alone, a class's line that opens the member's page of the class, a page's line drawn without a link,
 * no line to a directory, "Go to" from the member's own menu, and "See all" for the member's groups alone (ADM-13).
 */
final class MemberSearchTest extends PortalTestCase
{
    /** The path of the search's groups at the API, under which each group's lines are read. */
    private const string GROUPS = '/api/v1/searchGroups';

    /** The search of every group at once. */
    private const string SEARCH = '/api/v1/searchGroups';

    public function test_the_members_header_holds_the_box_which_sends_its_words_to_the_members_results_page(): void
    {
        $this->signInAsMember();

        $page = $this->get('/portal/search');

        $page->assertOk();
        $page->assertSee('action="http://localhost/portal/search" role="search" aria-label="Search" data-mh-search', false);
        $page->assertSee('<details class="mh-search-bar" data-testid="searchBar">', false);
        $this->assertSame(2, preg_match_all('#action="http://localhost/portal/search" role="search" aria-label="Search" data-mh-search="#', (string) $page->getContent()), 'The box and the bar each send their words to the results page.');
        $this->assertMatchesRegularExpression('#<script src="/assets/search\.js\?v=\d+" defer></script>#', (string) $page->getContent());
        $page->assertSee('data-testid="portalNavigation"', false);
    }

    public function test_a_members_search_asks_for_the_members_groups_alone_and_each_line_opens_its_page_in_the_members_area(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', self::SEARCH, 200, AdminSearchTest::found([
            AdminSearchTest::group('programs', [AdminSearchTest::line('lathe', 'Lathe basics', [['start' => 0, 'length' => 5]])], 'more'),
            AdminSearchTest::group('documents', [AdminSearchTest::line('rules', 'Shop rules')]),
        ]));

        $page = $this->get('/portal/search?search=lathe');

        $page->assertOk();
        $calls = $this->api->callsTo('GET', self::SEARCH);
        $this->assertCount(1, $calls);
        $this->assertSame(['search' => 'lathe', 'groups' => 'programs,documents', 'resultLimit' => '8'], $calls[0]['query']);
        $page->assertSeeInOrder(['>Programs<', '>Documents<'], false)->assertDontSee('>Sessions<', false);
        $page->assertSee('href="http://localhost/programs/'.A::id('lathe').'" data-mh-combobox-option data-testid="searchResult"', false);
        $page->assertSee('<mark>Lathe</mark> basics', false);
        $page->assertSee('<div class="list-group-item mh-search__line" data-mh-combobox-line data-testid="searchResult" >', false)->assertDontSee(A::id('rules'));
        $page->assertSee('href="http://localhost/portal/search/programs?search=lathe" data-mh-combobox-option data-testid="searchSeeAll"', false)->assertSee('See all programs');
        $this->assertStringNotContainsString('/admin/', self::outsideDeveloperGroup($page));
        $page->assertDontSee('?from=', false);
    }

    public function test_a_members_results_hold_no_line_to_a_directory(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', self::SEARCH, 200, AdminSearchTest::found([]));

        $page = $this->get('/portal/search?search=sam+sample');

        $page->assertOk()->assertSee('data-testid="nothingFound"', false);
        $page->assertDontSee('/portal/directory', false)->assertDontSee('website directory');
    }

    public function test_go_to_offers_the_members_own_menu(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', self::SEARCH, 503, A::refusal('unavailable', 'Search is not set up yet.'));

        $page = $this->get('/portal/search?search=prof');

        $page->assertOk();
        $page->assertSee('Search is not set up yet.');
        $page->assertSee('<a class="list-group-item list-group-item-action mh-search__line" href="http://localhost/portal/profile" data-mh-combobox-option data-testid="goToLine">', false);
        $this->assertStringNotContainsString('href="http://localhost/admin', self::outsideDeveloperGroup($page));
    }

    public function test_see_all_of_the_documents_is_at_the_documents_address_and_the_old_one_leads_there(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', self::GROUPS.'/documents/results', 200, A::list([AdminSearchTest::line('rules', 'Shop rules')]));

        $this->get('/portal/search/documents?search=rules')->assertOk()->assertSee('Shop rules');
        $this->assertCount(1, $this->api->callsTo('GET', self::GROUPS.'/documents/results'));
        $this->get('/portal/search/pages?search=rules')->assertStatus(301)->assertRedirect('http://localhost/portal/search/documents?search=rules');
        $this->api->respond('GET', self::SEARCH, 200, AdminSearchTest::found([AdminSearchTest::group('documents', [AdminSearchTest::line('rules', 'Shop rules')], 'more')]));
        $this->get('/portal/search?search=rules')->assertSee('href="http://localhost/portal/search/documents?search=rules" data-mh-combobox-option data-testid="searchSeeAll"', false);
    }

    public function test_see_all_is_offered_for_the_members_groups_alone(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', self::GROUPS.'/programs/results', 200, A::list([AdminSearchTest::line('lathe', 'Lathe basics')]));

        $programs = $this->get('/portal/search/programs?search=lathe');

        $programs->assertOk();
        $programs->assertSee('href="http://localhost/programs/'.A::id('lathe').'"', false);
        $this->get('/portal/search/people?search=lathe')->assertNotFound();
        $this->get('/portal/search/sessions?search=lathe')->assertNotFound();
        $this->assertSame([], $this->api->callsTo('GET', self::GROUPS.'/people/results'));
        $this->assertSame([], $this->api->callsTo('GET', self::GROUPS.'/sessions/results'));
    }
}
