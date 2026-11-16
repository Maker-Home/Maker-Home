<?php

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Http\Controllers\Search\ShowSearchResults;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * Search in the member's area (docs/design.md D212), with the client faked: the box in the member's
 * header, a search that asks for the member's groups alone, an event's line that opens the event's own
 * page, a page's line drawn without a link, the line to the directory where the frontend has its page,
 * "Go to" from the member's own menu, and "See all" for the member's groups alone.
 */
final class MemberSearchTest extends PortalTestCase
{
    /** The search's path at the API. */
    private const string GROUPS = '/api/v1/searchGroups';

    /**
     * Give the frontend a page of the directory, as the package that builds it will.
     */
    private function withDirectoryPage(): void
    {
        Route::middleware('web')->get('/portal/directory', static fn (): string => 'The directory')->name(ShowSearchResults::DIRECTORY_ROUTE);
        $this->app->make(Router::class)->getRoutes()->refreshNameLookups();
    }

    public function test_the_members_header_holds_the_box_which_sends_its_words_to_the_members_results_page(): void
    {
        $this->signInAsMember();

        $page = $this->get('/portal/search');

        $page->assertOk();
        $page->assertSee('action="http://localhost/portal/search" data-mh-search data-testid="searchBox"', false);
        $page->assertSee('href="http://localhost/portal/search" aria-label="Search" data-testid="searchLink"', false);
        $this->assertMatchesRegularExpression('#<script src="/assets/search\.js\?v=\d+" defer></script>#', (string) $page->getContent());
        $page->assertSee('data-testid="portalNavigation"', false);
    }

    public function test_a_members_search_asks_for_the_members_groups_alone_and_each_line_opens_its_page_in_the_members_area(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', self::GROUPS, 200, AdminSearchTest::found([
            AdminSearchTest::group('events', [AdminSearchTest::line('open', 'Open night', [['start' => 0, 'length' => 4]], 'Main room')], 'more'),
            AdminSearchTest::group('pages', [AdminSearchTest::line('rules', 'Shop rules')]),
        ]));

        $page = $this->get('/portal/search?search=open');

        $page->assertOk();
        $calls = $this->api->callsTo('GET', self::GROUPS);
        $this->assertCount(1, $calls);
        $this->assertSame(['search' => 'open', 'groups' => 'events,pages', 'resultLimit' => '8'], $calls[0]['query']);
        $page->assertSeeInOrder(['>Events<', '>Pages<'], false);
        $page->assertSee('href="http://localhost/events/'.A::id('open').'" data-mh-search-result data-testid="searchResult"', false);
        $page->assertSee('<mark>Open</mark> night', false);
        $page->assertSee('<div class="list-group-item mh-search__line" data-testid="searchResult" >', false)->assertDontSee(A::id('rules'));
        $page->assertSee('href="http://localhost/portal/search/events?search=open" data-mh-search-result data-testid="searchSeeAll"', false)->assertSee('See all events');
        $page->assertDontSee('/admin/', false);
    }

    public function test_a_members_results_lead_to_the_directory_with_the_words_where_the_frontend_has_its_page(): void
    {
        $this->withDirectoryPage();
        $this->signInAsMember();
        $this->api->answer('GET', self::GROUPS, 200, AdminSearchTest::found([]));

        $page = $this->get('/portal/search?search=sam+sample');

        $page->assertOk();
        $page->assertSee('data-testid="searchDirectory"', false);
        $page->assertSee('<a class="list-group-item list-group-item-action mh-search__line" href="http://localhost/portal/directory?search=sam%20sample" data-mh-search-result>', false);
        $page->assertSee('Look for “sam sample” in the member directory');
    }

    public function test_with_no_directory_page_no_line_leads_to_one(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', self::GROUPS, 200, AdminSearchTest::found([]));

        $page = $this->get('/portal/search?search=sample');

        $page->assertOk();
        $page->assertDontSee('data-testid="searchDirectory"', false)->assertDontSee('member directory');
    }

    public function test_go_to_offers_the_members_own_menu(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', self::GROUPS, 503, A::refusal('unavailable', 'Search is not set up yet.'));

        $page = $this->get('/portal/search?search=prof');

        $page->assertOk();
        $page->assertSee('Search is not set up yet.');
        $page->assertSee('<a class="list-group-item list-group-item-action mh-search__line" href="http://localhost/portal/profile" data-mh-search-result data-testid="goToLine">', false);
        $page->assertDontSee('href="http://localhost/admin', false);
    }

    public function test_see_all_is_offered_for_the_members_groups_alone(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', self::GROUPS.'/events/results', 200, A::list([AdminSearchTest::line('open', 'Open night')]));

        $events = $this->get('/portal/search/events?search=open');

        $events->assertOk();
        $events->assertSee('href="http://localhost/events/'.A::id('open').'"', false);
        $this->get('/portal/search/people?search=open')->assertNotFound();
        $this->assertSame([], $this->api->callsTo('GET', self::GROUPS.'/people/results'));
    }
}
