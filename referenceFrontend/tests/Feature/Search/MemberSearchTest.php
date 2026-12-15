<?php

declare(strict_types=1);

namespace Tests\Feature\Search;

use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * Search in the member's area (docs/design.md D212), with the client faked: the box in the member's
 * header, a search that asks for the member's groups alone, a session's line that opens the session's own
 * page, a page's line drawn without a link, no line to a directory, "Go to" from the member's own menu,
 * and "See all" for the member's groups alone.
 */
final class MemberSearchTest extends PortalTestCase
{
    /** The search's path at the API. */
    private const string GROUPS = '/api/v1/searchGroups';

    public function test_the_members_header_holds_the_box_which_sends_its_words_to_the_members_results_page(): void
    {
        $this->signInAsMember();

        $page = $this->get('/portal/search');

        $page->assertOk();
        $page->assertSee('action="http://localhost/portal/search" role="search" aria-label="Search" data-mh-search', false);
        $page->assertSee('href="http://localhost/portal/search" aria-label="Search" data-testid="searchLink"', false);
        $this->assertMatchesRegularExpression('#<script src="/assets/search\.js\?v=\d+" defer></script>#', (string) $page->getContent());
        $page->assertSee('data-testid="portalNavigation"', false);
    }

    public function test_a_members_search_asks_for_the_members_groups_alone_and_each_line_opens_its_page_in_the_members_area(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', self::GROUPS, 200, AdminSearchTest::found([
            AdminSearchTest::group('sessions', [AdminSearchTest::line('open', 'Open night', [['start' => 0, 'length' => 4]], 'Main room')], 'more'),
            AdminSearchTest::group('documents', [AdminSearchTest::line('rules', 'Shop rules')]),
        ]));

        $page = $this->get('/portal/search?search=open');

        $page->assertOk();
        $calls = $this->api->callsTo('GET', self::GROUPS);
        $this->assertCount(1, $calls);
        $this->assertSame(['search' => 'open', 'groups' => 'sessions,documents', 'resultLimit' => '8'], $calls[0]['query']);
        $page->assertSeeInOrder(['>Sessions<', '>Documents<'], false);
        $page->assertSee('href="http://localhost/sessions/'.A::id('open').'" data-mh-combobox-option data-testid="searchResult"', false);
        $page->assertSee('<mark>Open</mark> night', false);
        $page->assertSee('<div class="list-group-item mh-search__line" data-mh-combobox-line data-testid="searchResult" >', false)->assertDontSee(A::id('rules'));
        $page->assertSee('href="http://localhost/portal/search/sessions?search=open" data-mh-combobox-option data-testid="searchSeeAll"', false)->assertSee('See all sessions');
        $this->assertStringNotContainsString('/admin/', self::outsideDeveloperGroup($page));
        $page->assertDontSee('?from=', false);
    }

    public function test_a_members_results_hold_no_line_to_a_directory(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', self::GROUPS, 200, AdminSearchTest::found([]));

        $page = $this->get('/portal/search?search=sam+sample');

        $page->assertOk()->assertSee('data-testid="nothingFound"', false);
        $page->assertDontSee('/portal/directory', false)->assertDontSee('website directory');
    }

    public function test_go_to_offers_the_members_own_menu(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', self::GROUPS, 503, A::refusal('unavailable', 'Search is not set up yet.'));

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
        $this->api->respond('GET', self::GROUPS, 200, AdminSearchTest::found([AdminSearchTest::group('documents', [AdminSearchTest::line('rules', 'Shop rules')], 'more')]));
        $this->get('/portal/search?search=rules')->assertSee('href="http://localhost/portal/search/documents?search=rules" data-mh-combobox-option data-testid="searchSeeAll"', false);
    }

    public function test_see_all_is_offered_for_the_members_groups_alone(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', self::GROUPS.'/sessions/results', 200, A::list([AdminSearchTest::line('open', 'Open night')]));

        $sessions = $this->get('/portal/search/sessions?search=open');

        $sessions->assertOk();
        $sessions->assertSee('href="http://localhost/sessions/'.A::id('open').'"', false);
        $this->get('/portal/search/people?search=open')->assertNotFound();
        $this->assertSame([], $this->api->callsTo('GET', self::GROUPS.'/people/results'));
    }
}
