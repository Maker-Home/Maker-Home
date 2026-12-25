<?php

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Enums\EnvironmentName;
use App\Support\Search\SearchGroupWords;
use Dom\HTMLDocument;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * Search in the admin's area, with the client faked: the box in the header of every admin page, the results page in
 * each of its states with each line a link to its record's page where the frontend has one, "Go to" from the admin menu
 * as the person is offered it, and "See all", one group a page at a time with its total (ADM-13).
 */
final class AdminSearchTest extends AdminScreenTestCase
{
    /** The path of the search's groups at the API, under which each group's lines are read. */
    private const string GROUPS = '/api/v1/searchGroups';

    /** The search of every group at once. */
    private const string SEARCH = '/api/v1/searchGroups';

    /** The server's sentence when no search plugin is in use. */
    private const string NOT_SET_UP = 'Search is not set up yet.';

    /** The server's sentence when the engine is down. */
    private const string NOT_WORKING = 'Search is not working right now. Every list still has its own filter.';

    /** The sentence for words that match nothing. */
    private const string NOTHING = 'No results for these words. Check the spelling, or try fewer words.';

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
            'etag' => '"r9c2c7983f2b49212c7c244eb9481081a"',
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
        return ['etag' => '"r7322e9ef4faa4c4b3fb285cfae81d9ca"', 'group' => $group, 'results' => A::list($lines, $nextCursor)];
    }

    /**
     * The search's answer.
     *
     * @param  list<array<string, mixed>>  $groups  The groups that have lines.
     * @return array<string, mixed>
     */
    public static function found(array $groups): array
    {
        return ['items' => $groups, 'nextCursor' => null, 'previousCursor' => null];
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

    public function test_every_admin_page_holds_the_box_which_sends_its_words_to_the_results_page_and_the_bar_that_stands_for_it(): void
    {
        $this->signInHolding(['events.program.view']);
        $this->api->respond('GET', '/api/v1/categories', 200, A::list([]));

        $page = $this->get('/admin/categories');

        self::assertAdminPage($page);
        $page->assertSee('<div class="mh-search mh-search--box" data-testid="searchBox">', false);
        $this->assertMatchesRegularExpression('#<div class="mh-combobox mh-combobox--float" id="headerSearch" data-mh-combobox data-mh-combobox-source="http://localhost/admin/search" data-mh-combobox-fewest="2"#', (string) $page->getContent(), 'The box is the kit\'s combobox, its list laid over the page.');
        $page->assertSee('<form method="get" action="http://localhost/admin/search" role="search" aria-label="Search" data-mh-search', false);
        $this->assertMatchesRegularExpression('#name="search" value=""\s+role="combobox"[^>]*placeholder="Search"#', (string) $page->getContent());
        $page->assertSee(SearchGroupWords::KEYS);
        $page->assertSee('<details class="mh-search-bar" data-testid="searchBar">', false);
        $page->assertSee('<summary class="btn btn-outline-primary btn-icon" aria-label="Search" data-testid="searchButton">', false);
        $this->assertMatchesRegularExpression('#<div class="mh-search mh-search-bar__panel">\s*<div class="mh-combobox mh-combobox--float" id="barSearch" data-mh-combobox data-mh-combobox-source="http://localhost/admin/search" data-mh-combobox-fewest="2" data-mh-combobox-before="none" data-mh-combobox-picks="one"\s+data-mh-combobox-opens\s*>\s*<form method="get" action="http://localhost/admin/search" role="search" aria-label="Search" data-mh-search#', (string) $page->getContent(), 'The bar holds the same combobox, which opens the results page.');
        $this->assertMatchesRegularExpression('#<script src="/assets/search\.js\?v=\d+" defer></script>#', (string) $page->getContent());
    }

    public function test_the_box_stands_after_the_brand_before_the_space_and_the_bars_magnifier_apart_before_the_account_menu(): void
    {
        $this->signInHolding(['events.program.view']);
        $this->api->respond('GET', '/api/v1/categories', 200, A::list([]));

        $content = (string) $this->get('/admin/categories')->getContent();

        $at = static fn (string $text): int|false => strpos($content, $text);
        $this->assertNotFalse($at('data-testid="organizationName"'));
        $this->assertNotFalse($at('class="mh-header__actions"'));
        $this->assertLessThan($at('data-testid="searchBox"'), $at('data-testid="organizationName"'));
        $this->assertLessThan($at('class="mh-header__space"'), $at('data-testid="searchBox"'));
        $this->assertLessThan($at('data-testid="searchBar"'), $at('class="mh-header__space"'));
        $this->assertLessThan($at('class="mh-header__actions"'), $at('data-testid="searchBar"'));
        $this->assertMatchesRegularExpression('#<div class="input-icon mh-combobox__box">\s*<span class="input-icon-addon"><svg[^>]*>.*?</svg>\s*</span>\s*<input type="search" class="form-control" id="headerSearch-field"#s', $content, 'The magnifier stands inside the field at its start.');
        $this->assertStringContainsString('<div class="mh-combobox__list" id="headerSearch-list" role="listbox" aria-label="Search" data-mh-combobox-list></div>', $content);
    }

    public function test_each_group_draws_its_own_number_of_lines_and_see_all_as_its_last_line_where_it_has_more(): void
    {
        $this->signInHolding(['members.person.identify', 'members.personList.view', 'events.session.view', 'events.sessionPublisher.view', 'members.plan.view', 'money.invoice.view']);
        $lines = static fn (string $word, int $count): array => array_map(static fn (int $at): array => self::line($word.$at, 'Sample '.$word.' '.$at), range(1, $count));
        $this->api->respond('GET', self::SEARCH, 200, self::found([
            self::group('people', $lines('person', 9)),
            self::group('sessions', $lines('event', 5)),
            self::group('invoices', $lines('invoice', 5), 'invoicesNext'),
            self::group('plans', $lines('plan', 4)),
            self::group('payments', $lines('payment', 3)),
        ]));

        $page = $this->get('/admin/search?search=sample');

        self::assertAdminPage($page);
        $document = HTMLDocument::createFromString((string) $page->getContent(), LIBXML_NOERROR);
        $drawn = [];
        foreach ($document->querySelectorAll('[data-testid="searchGroup"]') as $group) {
            $last = null;
            foreach ($group->querySelectorAll('.list-group-item') as $line) {
                $last = $line;
            }
            $drawn[trim((string) $group->querySelector('.card-title')?->textContent)] = [
                count($group->querySelectorAll('[data-testid="searchResult"]')),
                $last?->getAttribute('data-testid') === 'searchSeeAll' ? trim((string) $last->textContent) : null,
            ];
        }
        $this->assertSame([
            'People' => [8, 'See all people'],
            'Sessions' => [5, null],
            'Invoices' => [5, 'See all invoices'],
            'Plans' => [3, 'See all plans'],
            'Payments' => [3, null],
        ], $drawn, 'More lines than are drawn, or a further page, is shown as See all, the group\'s last line.');
        $page->assertSee('href="http://localhost/admin/search/people?search=sample" data-mh-combobox-option data-testid="searchSeeAll"', false);
        $page->assertDontSee('Sample person 9')->assertDontSee('Sample plan 4');
    }

    public function test_past_lines_come_after_the_others_each_in_the_servers_order_before_the_group_is_cut(): void
    {
        $this->signInHolding(['events.program.view']);
        $this->api->respond('GET', self::SEARCH, 200, self::found([self::group('programs', [
            self::line('first', 'First gone', past: true),
            self::line('second', 'Second kept'),
            self::line('third', 'Third gone', past: true),
            self::line('fourth', 'Fourth kept'),
        ])]));

        $page = $this->get('/admin/search?search=program');

        self::assertAdminPage($page);
        $this->assertSame(['Second kept', 'Fourth kept', 'First gone Deleted'], self::texts($page, '[data-testid="searchResult"]'));
        $this->assertSame(['See all programs'], self::texts($page, '[data-testid="searchSeeAll"]'));
    }

    public function test_the_page_with_words_does_not_take_the_focus_from_them(): void
    {
        $this->signInHolding([]);
        $this->api->respond('GET', self::SEARCH, 200, self::found([]));

        $page = $this->get('/admin/search?search=anything');

        self::assertAdminPage($page);
        $page->assertSee('data-mh-search-page="data-mh-search-page" data-mh-target="searchResults" data-testid="searchPageBox"', false)->assertSee('value="anything"', false)->assertDontSee('autofocus', false);
    }

    public function test_a_match_is_marked_inside_a_search_line_whose_stylesheet_leaves_the_word_whole(): void
    {
        $this->signInHolding(['members.plan.view']);
        $this->api->respond('GET', self::SEARCH, 200, self::found([self::group('plans', [self::line('plan', 'Sample plan', [['start' => 0, 'length' => 3]])])]));

        $page = $this->get('/admin/search?search=sam');

        self::assertAdminPage($page);
        $page->assertSee('<span class="mh-search__title"><mark>Sam</mark>ple plan</span>', false);
        $sheet = (string) file_get_contents(public_path('assets/app.css'));
        $this->assertMatchesRegularExpression('/\.mh-search__line mark \{[^}]*padding: 0;[^}]*background: none;[^}]*\}/', $sheet, 'A mark has no padding and no background, so a word is never split.');
    }

    public function test_lines_in_several_groups_stand_under_their_headings_in_the_servers_order_each_a_link_to_its_page(): void
    {
        $this->signInHolding(['members.person.identify', 'members.personList.view', 'events.session.view', 'events.sessionPublisher.view', 'members.plan.view']);
        $this->api->respond('GET', self::SEARCH, 200, self::found([
            self::group('people', [self::line('alex', 'Alex Sample', [['start' => 0, 'length' => 4]], 'Sample plan · In good standing')]),
            self::group('sessions', [self::line('open', 'Open night', detail: 'Main room')], 'eventsNext'),
            self::group('plans', [self::line('plan', 'Sample plan')]),
        ]));

        $page = $this->get('/admin/search?search=alex');

        self::assertAdminPage($page);
        $this->assertSame(['People', 'Sessions', 'Plans'], self::texts($page, '[data-testid="searchGroup"] .card-title'));
        $page->assertSee('href="http://localhost/admin/people/'.A::id('alex').'?from=', false);
        $page->assertSee('href="http://localhost/admin/sessions/'.A::id('open').'?from=', false);
        $page->assertSee('href="http://localhost/admin/plans/'.A::id('plan').'" data-mh-combobox-option data-testid="searchResult"', false);
        $page->assertSee('<mark>Alex</mark> Sample', false);
        $page->assertSee('Sample plan · In good standing');
        $this->assertSame(['See all sessions'], self::texts($page, '[data-testid="searchSeeAll"]'), 'Only the group the server offers a further page of has See all.');
        $page->assertSee('href="http://localhost/admin/search/sessions?search=alex" data-mh-combobox-option data-testid="searchSeeAll"', false);
        $page->assertDontSee('mh-card__more', false);
        $page->assertSee('value="alex"', false)->assertDontSee(self::NOTHING);
        $calls = $this->api->callsTo('GET', self::SEARCH);
        $this->assertCount(1, $calls);
        $this->assertSame(['search' => 'alex', 'resultLimit' => '8'], $calls[0]['query'], 'The admin\'s area asks for every group, eight lines of each, and the server leaves out what the person may not search.');
    }

    public function test_one_group_alone_is_drawn_when_one_has_lines(): void
    {
        $this->signInHolding(['events.program.view']);
        $this->api->respond('GET', self::SEARCH, 200, self::found([self::group('programs', [self::line('wood', 'Woodworking basics')])]));

        $page = $this->get('/admin/search?search=wood');

        self::assertAdminPage($page);
        $this->assertSame(['Programs'], self::texts($page, '[data-testid="searchGroup"] .card-title'));
        $page->assertSee('href="http://localhost/admin/programs/'.A::id('wood').'"', false)->assertDontSee('See all');
    }

    public function test_words_that_match_nothing_say_so_and_what_to_try(): void
    {
        $this->signInHolding([]);
        $this->api->respond('GET', self::SEARCH, 200, self::found([]));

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
        $this->assertSame([], $this->api->callsTo('GET', self::SEARCH));
        $page->assertDontSee(self::NOTHING)->assertDontSee('data-testid="searchGoTo"', false);
    }

    public function test_the_page_with_nothing_typed_is_the_box_alone(): void
    {
        $this->signInHolding([]);

        $page = $this->get('/admin/search');

        self::assertAdminPage($page);
        $page->assertSee('data-mh-search-page="data-mh-search-page" data-mh-target="searchResults" data-testid="searchPageBox"', false)->assertSee('<label class="form-label visually-hidden" for="searchWords-field">Search</label>', false);
        $this->assertMatchesRegularExpression('#id="searchWords-field" name="search" value=""\s+autocomplete="off" maxlength="100"\s+autofocus#', (string) $page->getContent(), 'A box in the live mode is no combobox of a list, and takes the focus with nothing typed.');
        $page->assertDontSee('Words to find');
        $this->assertSame([], $this->api->callsTo('GET', self::SEARCH));
        $page->assertDontSee('data-testid="searchTooShort"', false)->assertDontSee(self::NOTHING);
    }

    public function test_search_pressed_in_place_is_answered_with_the_results_part_an_empty_search_included(): void
    {
        $this->signInHolding([]);
        $this->api->respond('GET', self::SEARCH, 200, self::found([]));

        $empty = InPlace::part((string) $this->get('/admin/search?search=', InPlace::read('searchResults'))->assertOk()->getContent(), 'searchResults');
        $found = InPlace::part((string) $this->get('/admin/search?search=zzqq', InPlace::read('searchResults'))->assertOk()->getContent(), 'searchResults');

        $this->assertStringNotContainsString(self::NOTHING, $empty);
        $this->assertStringContainsString(self::NOTHING, $found);
    }

    public function test_search_not_set_up_says_so_in_the_servers_words_and_go_to_still_works(): void
    {
        $this->signInHolding(['members.plan.view']);
        $this->api->respond('GET', self::SEARCH, 503, A::refusal('unavailable', self::NOT_SET_UP));

        $page = $this->get('/admin/search?search=plans');

        self::assertAdminPage($page);
        $page->assertSee('data-testid="searchUnavailable"', false)->assertSee(self::NOT_SET_UP);
        $this->assertSame(['Ops Settings › Plans'], self::texts($page, '[data-testid="goToLine"]'));
        $page->assertSee('href="http://localhost/admin/plans" data-mh-combobox-option data-testid="goToLine"', false);
        $page->assertDontSee(self::NOTHING)->assertDontSee('A developer\'s message the page never shows.');
    }

    public function test_search_not_working_says_so_in_the_servers_words(): void
    {
        $this->signInHolding([]);
        $this->api->respond('GET', self::SEARCH, 503, A::refusal('unavailable', self::NOT_WORKING));

        $page = $this->get('/admin/search?search=anything');

        self::assertAdminPage($page);
        $page->assertSee('data-testid="searchUnavailable"', false)->assertSee(self::NOT_WORKING);
        $page->assertDontSee(self::NOTHING)->assertDontSee('data-testid="refusal"', false);
    }

    public function test_words_the_server_refuses_are_shown_with_what_to_change(): void
    {
        $this->signInHolding([]);
        $this->api->respond('GET', self::SEARCH, 400, A::refusal('invalidArgument', 'Check the fields marked.', ['search' => 'Type eight words at most.']));

        $page = $this->get('/admin/search?search=one+two+three+four+five+six+seven+eight+nine');

        self::assertAdminPage($page);
        $page->assertSee('data-testid="refusal"', false)->assertSee('Check the fields marked.')->assertSee('Type eight words at most.');
    }

    public function test_any_other_refusal_is_answered_as_every_screen_answers_it(): void
    {
        $this->signInHolding([]);
        $this->api->respond('GET', self::SEARCH, 403, A::refusal('permissionMissing', 'You may not search.', permission: 'system.search.view'));

        $page = $this->get('/admin/search?search=alex');

        self::assertAdminPage($page, 403);
        $page->assertSee('data-testid="refusal"', false)->assertSee('You may not search.')->assertDontSee('data-testid="searchUnavailable"', false);
    }

    public function test_a_past_line_is_greyed_and_says_which_in_its_groups_word(): void
    {
        $this->signInHolding(['events.program.view', 'events.session.view', 'events.sessionPublisher.view']);
        $this->api->respond('GET', self::SEARCH, 200, self::found([
            self::group('sessions', [self::line('over', 'Old night', detail: 'Canceled', past: true)]),
            self::group('programs', [self::line('gone', 'Old program', past: true), self::line('kept', 'New program')]),
        ]));

        $page = $this->get('/admin/search?search=old');

        self::assertAdminPage($page);
        $this->assertSame(['Past', 'Deleted'], self::texts($page, '[data-testid="searchLinePast"]'));
        $page->assertSee('<a class="list-group-item list-group-item-action mh-search__line text-secondary" href="http://localhost/admin/programs/'.A::id('gone').'" data-mh-combobox-option data-testid="searchResult"  data-past >', false);
        $page->assertSee('<a class="list-group-item list-group-item-action mh-search__line" href="http://localhost/admin/programs/'.A::id('kept').'" data-mh-combobox-option data-testid="searchResult" >', false);
    }

    public function test_a_group_with_no_page_of_its_own_draws_its_lines_without_a_link(): void
    {
        $this->signInHolding(['money.invoice.view']);
        $this->api->respond('GET', self::SEARCH, 200, self::found([
            self::group('invoices', [self::line('bill', 'Sample Payer', detail: '$25.00 owed')]),
            self::group('documents', [self::line('page', 'Sample page')]),
        ]));

        $page = $this->get('/admin/search?search=sample');

        self::assertAdminPage($page);
        $page->assertSee('<div class="list-group-item mh-search__line" data-mh-combobox-line data-testid="searchResult" >', false);
        $page->assertDontSee(A::id('bill'))->assertDontSee(A::id('page'));
    }

    public function test_each_piece_of_a_title_is_escaped_and_a_mark_past_the_text_draws_nothing_wrong(): void
    {
        $this->signInHolding(['members.plan.view']);
        $this->api->respond('GET', self::SEARCH, 200, self::found([self::group('plans', [
            self::line('tags', '<b>Fish</b> & chips', [['start' => 3, 'length' => 4], ['start' => 14, 'length' => 40]]),
        ])]));

        $page = $this->get('/admin/search?search=fish+chips');

        self::assertAdminPage($page);
        $page->assertSee('&lt;b&gt;<mark>Fish</mark>&lt;/b&gt; &amp; <mark>chips</mark>', false);
        $page->assertDontSee('<b>Fish', false);
    }

    public function test_go_to_offers_only_the_entries_the_persons_menu_offers(): void
    {
        $this->signInHolding(['events.program.view']);
        $this->api->respond('GET', self::SEARCH, 200, self::found([]));

        $page = $this->get('/admin/search?search=roles');

        self::assertAdminPage($page);
        $page->assertDontSee('data-testid="searchGoTo"', false)->assertSee(self::NOTHING);

        $this->signInHolding(['events.program.view']);
        $this->api->respond('GET', self::SEARCH, 200, self::found([]));
        $programs = $this->get('/admin/search?search=progr');

        $this->assertSame(['Programs › Programs'], self::texts($programs, '[data-testid="goToLine"]'));
        $programs->assertDontSee(self::NOTHING);
    }

    public function test_one_search_asks_the_server_once_beside_the_two_calls_of_the_frame(): void
    {
        $this->app->instance(EnvironmentName::class, EnvironmentName::Local);
        $this->signInHolding([]);
        $this->api->respond('GET', self::SEARCH, 200, self::found([]));

        $page = $this->get('/admin/search?search=anything');

        $page->assertOk();
        $operations = self::texts($page, '[data-testid="devBarCall"] .mh-devbar__operation');
        sort($operations);
        $this->assertSame(['listSearchGroups', 'readCurrentToken', 'readOrganization'], $operations);
        $this->assertCount(3, $this->api->calls);
    }

    public function test_see_all_of_the_documents_is_at_the_documents_address_and_the_old_one_leads_there(): void
    {
        $this->signInHolding(['messages.document.view']);
        $path = self::GROUPS.'/documents/results';
        $this->api->respond('GET', $path, 200, A::list([self::line('rules', 'Shop rules')], 'pageTwo'));

        $page = $this->get('/admin/search/documents?search=rules');

        self::assertAdminPage($page);
        $this->assertSame(['Documents'], self::texts($page, '[data-testid="searchGroup"] .card-title'));
        $page->assertSee('href="http://localhost/admin/search/documents?search=rules&amp;cursor=pageTwo&amp;before%5B0%5D=" rel="next"', false);
        $this->assertCount(1, $this->api->callsTo('GET', $path));
        $this->get('/admin/search/pages?search=rules')->assertStatus(301)->assertRedirect('http://localhost/admin/search/documents?search=rules');
    }

    public function test_see_all_lists_one_group_a_page_at_a_time_with_next_and_previous_and_its_total(): void
    {
        $this->signInHolding(['events.session.view', 'events.sessionPublisher.view']);
        $path = self::GROUPS.'/sessions/results';
        $this->api->respond('GET', $path, 200, [...A::list([self::line('first', 'Open night')], 'pageTwo'), 'totalSize' => 248, 'totalSizeIsMore' => true]);
        $this->api->respond('GET', $path, 200, [...A::list([self::line('second', 'Late night')], 'pageThree'), 'totalSize' => 248, 'totalSizeIsMore' => true]);
        $this->api->respond('GET', $path, 200, A::list([self::line('third', 'Last night')]));

        $first = $this->get('/admin/search/sessions?search=night');

        self::assertAdminPage($first);
        $this->assertSame(['Sessions'], self::texts($first, '[data-testid="searchGroup"] .card-title'));
        $first->assertSee('href="http://localhost/admin/sessions/'.A::id('first').'?from=', false);
        $first->assertSee('<li class="page-item disabled"><span class="page-link">Previous page</span></li>', false);
        $first->assertSee('href="http://localhost/admin/search/sessions?search=night&amp;cursor=pageTwo&amp;before%5B0%5D=" rel="next"', false);
        $first->assertSee('href="http://localhost/admin/search?search=night"', false);
        $this->assertSame(['search' => 'night', 'limit' => '50', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', $path)[0]['query']);

        $second = $this->get('/admin/search/sessions?search=night&cursor=pageTwo&before[0]=');

        self::assertAdminPage($second);
        $this->assertSame(['search' => 'night', 'cursor' => 'pageTwo', 'limit' => '50', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', $path)[1]['query']);
        $second->assertSee('href="http://localhost/admin/search/sessions?search=night" rel="prev"', false);
        $second->assertSee('href="http://localhost/admin/search/sessions?search=night&amp;cursor=pageThree&amp;before%5B0%5D=&amp;before%5B1%5D=pageTwo" rel="next"', false);

        $third = $this->get('/admin/search/sessions?search=night&cursor=pageThree&before[0]=&before[1]=pageTwo');

        $third->assertSee('href="http://localhost/admin/search/sessions?search=night&amp;cursor=pageTwo&amp;before%5B0%5D=" rel="prev"', false);
        $third->assertSee('<li class="page-item disabled"><span class="page-link">Next page</span></li>', false);
        $first->assertSeeInOrder(['data-testid="listTotal">248+ total</span>', 'data-testid="cursorPages"'], false);
        $second->assertSee('data-testid="listTotal">248+ total</span>', false);
        $third->assertDontSee('listTotal', false);
    }

    public function test_see_all_says_when_search_cannot_answer(): void
    {
        $this->signInHolding([]);
        $this->api->respond('GET', self::GROUPS.'/people/results', 503, A::refusal('unavailable', self::NOT_WORKING));

        $page = $this->get('/admin/search/people?search=alex');

        self::assertAdminPage($page);
        $page->assertSee(self::NOT_WORKING)->assertDontSee('data-testid="cursorPages"', false);
    }

    public function test_see_all_with_words_too_short_goes_back_to_the_results_page_and_an_unknown_group_is_not_found(): void
    {
        $this->signInHolding([]);

        $this->get('/admin/search/people?search=a')->assertRedirect('http://localhost/admin/search?search=a');
        $this->get('/admin/search/people')->assertRedirect('http://localhost/admin/search');
        $this->get('/admin/search/nothingHere?search=alex')->assertNotFound();
        $this->assertSame([], $this->api->callsTo('GET', self::GROUPS.'/people/results'));
    }
}
