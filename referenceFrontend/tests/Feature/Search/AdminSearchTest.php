<?php

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Enums\EnvironmentName;
use Dom\HTMLDocument;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * Search in the admin's area (docs/design.md D212), with the client faked: the box in the header of
 * every admin page, the results page in each of its states, each line a link to its record's page where
 * the frontend has one, "Go to" from the admin menu as the person is offered it, and "See all", one
 * group a page at a time with no total.
 */
final class AdminSearchTest extends AdminScreenTestCase
{
    /** The search's path at the API. */
    private const string GROUPS = '/api/v1/searchGroups';

    /** The server's sentence when no search plugin is in use. */
    private const string NOT_SET_UP = 'Search is not set up yet.';

    /** The server's sentence when the engine is down. */
    private const string NOT_WORKING = 'Search is not working right now. Every list still has its own filter.';

    /** The sentence for words that match nothing. */
    private const string NOTHING = 'Nothing found for these words. Check the spelling, or try fewer words.';

    /**
     * A line as the API answers it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $title  Its title.
     * @param  list<array{start: int, length: int}>  $marks  The places to mark in the title.
     * @param  ?string  $detail  Its detail, unmarked, or null.
     * @param  bool  $past  Whether it is past.
     * @return array<string, mixed>
     */
    public static function line(string $word, string $title, array $marks = [], ?string $detail = null, bool $past = false): array
    {
        return [
            'id' => A::id($word),
            'title' => ['text' => $title, 'marks' => $marks],
            'detail' => $detail === null ? null : ['text' => $detail, 'marks' => []],
            'past' => $past,
        ];
    }

    /**
     * A group with its first lines, as the API answers it.
     *
     * @param  string  $group  The group's key.
     * @param  list<array<string, mixed>>  $lines  Its lines.
     * @param  ?string  $nextCursor  The cursor of a further page, or null.
     * @return array<string, mixed>
     */
    public static function group(string $group, array $lines, ?string $nextCursor = null): array
    {
        return ['group' => $group, 'lines' => A::list($lines, $nextCursor)];
    }

    /**
     * The search's answer.
     *
     * @param  list<array<string, mixed>>  $groups  The groups that have lines.
     * @return array<string, mixed>
     */
    public static function found(array $groups): array
    {
        return ['items' => $groups];
    }

    /**
     * The text of the elements a selector finds on a page, each with its spaces made single.
     *
     * @param  TestResponse<Response>  $page  The page.
     * @param  string  $selector  The selector.
     * @return list<string>
     */
    private static function texts(TestResponse $page, string $selector): array
    {
        $document = HTMLDocument::createFromString((string) $page->getContent(), LIBXML_NOERROR);
        $texts = [];
        foreach ($document->querySelectorAll($selector) as $element) {
            $texts[] = trim((string) preg_replace('/\s+/u', ' ', (string) $element->textContent));
        }

        return $texts;
    }

    public function test_every_admin_page_holds_the_box_which_sends_its_words_to_the_results_page_and_a_phone_its_link(): void
    {
        $this->signInHolding(['events.room.view']);
        $this->api->answer('GET', '/api/v1/rooms', 200, A::list([]));

        $page = $this->get('/admin/rooms');

        self::assertAdminPage($page);
        $page->assertSee('<form class="mh-search d-none d-md-block position-relative" role="search" aria-label="Search" method="get" action="http://localhost/admin/search" data-mh-search data-testid="searchBox">', false);
        $page->assertSee('name="search" placeholder="Search"', false);
        $page->assertSee('data-mh-search-under hidden', false);
        $page->assertSee('<a class="btn btn-ghost-secondary btn-icon d-md-none" href="http://localhost/admin/search" aria-label="Search" data-testid="searchLink">', false);
        $this->assertMatchesRegularExpression('#<script src="/assets/search\.js\?v=\d+" defer></script>#', (string) $page->getContent());
    }

    public function test_lines_in_several_groups_stand_under_their_headings_in_the_servers_order_each_a_link_to_its_page(): void
    {
        $this->signInHolding(['members.person.list', 'events.event.viewAll', 'members.plan.view']);
        $this->api->answer('GET', self::GROUPS, 200, self::found([
            self::group('people', [self::line('alex', 'Alex Sample', [['start' => 0, 'length' => 4]], 'Sample plan · In good standing')]),
            self::group('events', [self::line('open', 'Open night', detail: 'Main room')], 'eventsNext'),
            self::group('plans', [self::line('plan', 'Sample plan')]),
        ]));

        $page = $this->get('/admin/search?search=alex');

        self::assertAdminPage($page);
        $this->assertSame(['People', 'Events', 'Plans'], self::texts($page, '[data-testid="searchGroup"] .card-title'));
        $page->assertSee('href="http://localhost/admin/people/'.A::id('alex').'" data-testid="searchLine"', false);
        $page->assertSee('href="http://localhost/admin/events/'.A::id('open').'" data-testid="searchLine"', false);
        $page->assertSee('href="http://localhost/admin/plans/'.A::id('plan').'" data-testid="searchLine"', false);
        $page->assertSee('<mark>Alex</mark> Sample', false);
        $page->assertSee('Sample plan · In good standing');
        $this->assertSame(1, substr_count((string) $page->getContent(), '>See all<'), 'Only the group the server offers a further page of has See all.');
        $page->assertSee('<a class="mh-card__more" href="http://localhost/admin/search/events?search=alex">See all', false);
        $page->assertSee('value="alex"', false)->assertDontSee(self::NOTHING);
        $calls = $this->api->callsTo('GET', self::GROUPS);
        $this->assertCount(1, $calls);
        $this->assertSame(['search' => 'alex'], $calls[0]['query'], 'The admin\'s area asks for every group, and the server leaves out what the person may not search.');
    }

    public function test_one_group_alone_is_drawn_when_one_has_lines(): void
    {
        $this->signInHolding(['events.course.view']);
        $this->api->answer('GET', self::GROUPS, 200, self::found([self::group('courses', [self::line('wood', 'Woodworking basics')])]));

        $page = $this->get('/admin/search?search=wood');

        self::assertAdminPage($page);
        $this->assertSame(['Courses'], self::texts($page, '[data-testid="searchGroup"] .card-title'));
        $page->assertSee('href="http://localhost/admin/courses/'.A::id('wood').'"', false)->assertDontSee('See all');
    }

    public function test_words_that_match_nothing_say_so_and_what_to_try(): void
    {
        $this->signInHolding([]);
        $this->api->answer('GET', self::GROUPS, 200, self::found([]));

        $page = $this->get('/admin/search?search=zzqq');

        self::assertAdminPage($page);
        $page->assertSee('data-testid="nothingFound"', false)->assertSee(self::NOTHING);
        $page->assertDontSee('data-testid="searchGroup"', false)->assertDontSee('data-testid="searchGoTo"', false);
    }

    public function test_words_too_short_are_not_asked_about_and_the_page_says_how_many_to_type(): void
    {
        $this->signInHolding(['members.plan.view']);

        $page = $this->get('/admin/search?search=+p+');

        self::assertAdminPage($page);
        $page->assertSee('data-testid="searchTooShort"', false)->assertSee('Type at least two letters to search.');
        $this->assertSame([], $this->api->callsTo('GET', self::GROUPS));
        $page->assertDontSee(self::NOTHING)->assertDontSee('data-testid="searchGoTo"', false);
    }

    public function test_the_page_with_nothing_typed_is_the_box_alone(): void
    {
        $this->signInHolding([]);

        $page = $this->get('/admin/search');

        self::assertAdminPage($page);
        $page->assertSee('data-testid="searchPageBox"', false)->assertSee('<label class="form-label" for="searchWords">Words to find</label>', false);
        $this->assertSame([], $this->api->callsTo('GET', self::GROUPS));
        $page->assertDontSee('data-testid="searchTooShort"', false)->assertDontSee(self::NOTHING);
    }

    public function test_search_not_set_up_says_so_in_the_servers_words_and_go_to_still_works(): void
    {
        $this->signInHolding(['members.plan.view']);
        $this->api->answer('GET', self::GROUPS, 503, A::refusal('unavailable', self::NOT_SET_UP));

        $page = $this->get('/admin/search?search=plans');

        self::assertAdminPage($page);
        $page->assertSee('data-testid="searchUnavailable"', false)->assertSee(self::NOT_SET_UP);
        $this->assertSame(['Plans in People'], self::texts($page, '[data-testid="goToLine"]'));
        $page->assertSee('href="http://localhost/admin/plans" data-testid="goToLine"', false);
        $page->assertDontSee(self::NOTHING)->assertDontSee('A developer\'s message the page never shows.');
    }

    public function test_search_not_working_says_so_in_the_servers_words(): void
    {
        $this->signInHolding([]);
        $this->api->answer('GET', self::GROUPS, 503, A::refusal('unavailable', self::NOT_WORKING));

        $page = $this->get('/admin/search?search=anything');

        self::assertAdminPage($page);
        $page->assertSee('data-testid="searchUnavailable"', false)->assertSee(self::NOT_WORKING);
        $page->assertDontSee(self::NOTHING)->assertDontSee('data-testid="refusal"', false);
    }

    public function test_words_the_server_refuses_are_shown_with_what_to_change(): void
    {
        $this->signInHolding([]);
        $this->api->answer('GET', self::GROUPS, 400, A::refusal('malformed', 'Check the fields marked.', ['search' => 'Type eight words at most.']));

        $page = $this->get('/admin/search?search=one+two+three+four+five+six+seven+eight+nine');

        self::assertAdminPage($page);
        $page->assertSee('data-testid="refusal"', false)->assertSee('Check the fields marked.')->assertSee('Type eight words at most.');
    }

    public function test_any_other_refusal_is_answered_as_every_screen_answers_it(): void
    {
        $this->signInHolding([]);
        $this->api->answer('GET', self::GROUPS, 403, A::refusal('permissionMissing', 'You may not search.', permission: 'system.search.own'));

        $page = $this->get('/admin/search?search=alex');

        self::assertAdminPage($page, 403);
        $page->assertSee('data-testid="refusal"', false)->assertSee('You may not search.')->assertDontSee('data-testid="searchUnavailable"', false);
    }

    public function test_a_past_line_is_greyed_and_says_which_in_its_groups_word(): void
    {
        $this->signInHolding(['events.course.view', 'events.event.viewAll']);
        $this->api->answer('GET', self::GROUPS, 200, self::found([
            self::group('events', [self::line('over', 'Old night', detail: 'Canceled', past: true)]),
            self::group('courses', [self::line('gone', 'Old course', past: true), self::line('kept', 'New course')]),
        ]));

        $page = $this->get('/admin/search?search=old');

        self::assertAdminPage($page);
        $this->assertSame(['Past', 'Retired'], self::texts($page, '[data-testid="searchLinePast"]'));
        $page->assertSee('<a class="list-group-item list-group-item-action text-secondary" href="http://localhost/admin/courses/'.A::id('gone').'" data-testid="searchLine"  data-past >', false);
        $page->assertSee('<a class="list-group-item list-group-item-action" href="http://localhost/admin/courses/'.A::id('kept').'" data-testid="searchLine" >', false);
    }

    public function test_a_group_with_no_page_of_its_own_draws_its_lines_without_a_link(): void
    {
        $this->signInHolding(['money.invoice.list']);
        $this->api->answer('GET', self::GROUPS, 200, self::found([
            self::group('invoices', [self::line('bill', 'Sample Payer', detail: '$25.00 owed')]),
            self::group('rooms', [self::line('room', 'Main room')]),
        ]));

        $page = $this->get('/admin/search?search=sample');

        self::assertAdminPage($page);
        $page->assertSee('<div class="list-group-item" data-testid="searchLine" >', false);
        $page->assertDontSee(A::id('bill'))->assertDontSee(A::id('room'));
    }

    public function test_each_piece_of_a_title_is_escaped_and_a_mark_past_the_text_draws_nothing_wrong(): void
    {
        $this->signInHolding(['members.plan.view']);
        $this->api->answer('GET', self::GROUPS, 200, self::found([self::group('plans', [
            self::line('tags', '<b>Fish</b> & chips', [['start' => 3, 'length' => 4], ['start' => 14, 'length' => 40]]),
        ])]));

        $page = $this->get('/admin/search?search=fish+chips');

        self::assertAdminPage($page);
        $page->assertSee('&lt;b&gt;<mark>Fish</mark>&lt;/b&gt; &amp; <mark>chips</mark>', false);
        $page->assertDontSee('<b>Fish', false);
    }

    public function test_go_to_offers_only_the_entries_the_persons_menu_offers(): void
    {
        $this->signInHolding(['events.room.view']);
        $this->api->answer('GET', self::GROUPS, 200, self::found([]));

        $page = $this->get('/admin/search?search=plans');

        self::assertAdminPage($page);
        $page->assertDontSee('data-testid="searchGoTo"', false)->assertSee(self::NOTHING);

        $this->signInHolding(['events.room.view']);
        $this->api->answer('GET', self::GROUPS, 200, self::found([]));
        $rooms = $this->get('/admin/search?search=roo');

        $this->assertSame(['Rooms in Events'], self::texts($rooms, '[data-testid="goToLine"]'));
        $rooms->assertDontSee(self::NOTHING);
    }

    public function test_one_search_asks_the_server_once_beside_the_two_calls_of_the_frame(): void
    {
        $this->app->instance(EnvironmentName::class, EnvironmentName::Local);
        $this->signInHolding([]);
        $this->api->answer('GET', self::GROUPS, 200, self::found([]));

        $page = $this->get('/admin/search?search=anything');

        $page->assertOk();
        $operations = self::texts($page, '[data-testid="devBarCall"] .mh-devbar__operation');
        sort($operations);
        $this->assertSame(['listSearchGroups', 'readCurrentToken', 'readOrganization'], $operations);
        $this->assertCount(3, $this->api->calls);
    }

    public function test_see_all_lists_one_group_a_page_at_a_time_with_next_and_previous_and_no_total(): void
    {
        $this->signInHolding(['events.event.viewAll']);
        $path = self::GROUPS.'/events/lines';
        $this->api->answer('GET', $path, 200, A::list([self::line('first', 'Open night')], 'pageTwo'));
        $this->api->answer('GET', $path, 200, A::list([self::line('second', 'Late night')], 'pageThree'));
        $this->api->answer('GET', $path, 200, A::list([self::line('third', 'Last night')]));

        $first = $this->get('/admin/search/events?search=night');

        self::assertAdminPage($first);
        $this->assertSame(['Events'], self::texts($first, '[data-testid="searchGroup"] .card-title'));
        $first->assertSee('href="http://localhost/admin/events/'.A::id('first').'"', false);
        $first->assertSee('<li class="page-item disabled"><span class="page-link">Previous</span></li>', false);
        $first->assertSee('href="http://localhost/admin/search/events?search=night&amp;cursor=pageTwo&amp;before%5B0%5D=" rel="next"', false);
        $first->assertSee('href="http://localhost/admin/search?search=night"', false);
        $this->assertSame(['search' => 'night'], $this->api->callsTo('GET', $path)[0]['query']);

        $second = $this->get('/admin/search/events?search=night&cursor=pageTwo&before[0]=');

        self::assertAdminPage($second);
        $this->assertSame(['search' => 'night', 'cursor' => 'pageTwo'], $this->api->callsTo('GET', $path)[1]['query']);
        $second->assertSee('href="http://localhost/admin/search/events?search=night" rel="prev"', false);
        $second->assertSee('href="http://localhost/admin/search/events?search=night&amp;cursor=pageThree&amp;before%5B0%5D=&amp;before%5B1%5D=pageTwo" rel="next"', false);

        $third = $this->get('/admin/search/events?search=night&cursor=pageThree&before[0]=&before[1]=pageTwo');

        $third->assertSee('href="http://localhost/admin/search/events?search=night&amp;cursor=pageTwo&amp;before%5B0%5D=" rel="prev"', false);
        $third->assertSee('<li class="page-item disabled"><span class="page-link">Next</span></li>', false);
        foreach ([$first, $second, $third] as $page) {
            $this->assertDoesNotMatchRegularExpression('/\b\d+ (lines|results|found)\b|\bof \d+\b/', strip_tags((string) $page->getContent()), 'No total is shown.');
        }
    }

    public function test_see_all_says_when_search_cannot_answer(): void
    {
        $this->signInHolding([]);
        $this->api->answer('GET', self::GROUPS.'/people/lines', 503, A::refusal('unavailable', self::NOT_WORKING));

        $page = $this->get('/admin/search/people?search=alex');

        self::assertAdminPage($page);
        $page->assertSee(self::NOT_WORKING)->assertDontSee('data-testid="searchPages"', false);
    }

    public function test_see_all_with_words_too_short_goes_back_to_the_results_page_and_an_unknown_group_is_not_found(): void
    {
        $this->signInHolding([]);

        $this->get('/admin/search/people?search=a')->assertRedirect('http://localhost/admin/search?search=a');
        $this->get('/admin/search/people')->assertRedirect('http://localhost/admin/search');
        $this->get('/admin/search/nothingHere?search=alex')->assertNotFound();
        $this->assertSame([], $this->api->callsTo('GET', self::GROUPS.'/people/lines'));
    }
}
