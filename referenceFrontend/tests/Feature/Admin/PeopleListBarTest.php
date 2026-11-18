<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\People\PeopleList;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Support\Facades\Blade;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The bar over the list of people, drawn from what the list declares, and stepping from a person's page
 * through the list it was opened from (docs/design.md ADM-1, API-5, SEC-10, R559): the filters shown from
 * the start and under Add filter, each choice a link to the list's address, Clear filters, Sort, the
 * built-in views, a row's link carrying the list's address, the person's page asking the neighbors with
 * the same filters and order, and a carried address that fails a check drawing no way to step.
 */
final class PeopleListBarTest extends AdminTestCase
{
    private const string PEOPLE = '/api/v1/people';

    private const string LIST = 'http://localhost/admin/people';

    /** Every permission that shows a field of the list. */
    private const array SEES_ALL = [
        PermissionKey::MembersPersonList, PermissionKey::MembersPersonView, PermissionKey::MembersMembershipView,
        PermissionKey::MembersPlanView, PermissionKey::MoneyPaymentMethodView,
    ];

    public function test_the_people_screen_registers_its_lists_declaration(): void
    {
        $this->assertEquals(PeopleList::declaration(), app(ListRegistry::class)->named('admin.people.index'));
    }

    public function test_the_list_opens_with_no_filter_set_four_filters_shown_and_the_rest_under_add_filter(): void
    {
        $this->holding(...self::SEES_ALL);
        $this->api->always('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER)]));
        $this->api->always('GET', '/api/v1/plans', 200, self::page([self::plan('PlanPlanPlanPlanPlan01')]));

        $page = (string) $this->get('/admin/people')->assertOk()->getContent();

        $this->assertSame([], $this->api->callsTo('GET', self::PEOPLE)[0]['query'], 'Nothing narrows the list that its address does not say.');
        $pills = self::part($page, 'pills');
        foreach (['standing' => 'Standing', 'planId' => 'Plan', 'suspended' => 'Suspended', 'hasSignIn' => 'Can sign in'] as $field => $label) {
            $this->assertMatchesRegularExpression('#data-testid="pill-'.$field.'">\s*<summary class="mh-pill" >'.$label.'<#', $pills, $label.' is shown, not set, reading its label alone.');
        }
        $this->assertStringNotContainsString('mh-pill--set', $pills);
        $more = self::menu($page, 'addFilter');
        $this->assertStringContainsString('<summary class="mh-pill mh-pill--add">Add filter', $more);
        $this->assertStringContainsString('<p class="mh-bar__heading">Has a chat account</p>', $more);
        $this->assertStringContainsString('<p class="mh-bar__heading">Saved payment method</p>', $more);
        $this->assertStringContainsString('href="'.self::LIST.'?hasChatAccount=yes" >Yes</a>', $more, 'A filter under Add filter applies at once.');
        $this->assertStringContainsString('href="'.self::LIST.'?savedMethod=none" >None that can be charged</a>', $more);
        $this->assertStringNotContainsString('>Any</a>', $more);
        $this->assertStringNotContainsString('data-testid="clearFilters"', $page);
        $this->assertMatchesRegularExpression('#<div class="mh-bar__filters" id="listBarFilters">#', $page, 'On a phone the filters fold under Filters while none is set.');
    }

    public function test_a_set_pill_is_filled_with_its_choice_and_each_choice_is_a_link_that_keeps_the_rest_and_starts_again_at_the_first_page(): void
    {
        $this->holding(...self::SEES_ALL);
        $this->api->always('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER)]));
        $this->api->always('GET', '/api/v1/plans', 200, self::page([self::plan('PlanPlanPlanPlanPlan01')]));

        $page = (string) $this->get('/admin/people?search=ada&standing=lapsed&planId=PlanPlanPlanPlanPlan01&sort=-name&cursor=pageTwo')->assertOk()->getContent();

        $standing = self::menu($page, 'pill-standing');
        $this->assertStringContainsString('<summary class="mh-pill mh-pill--set"  aria-current="true" >Standing: Lapsed', $standing);
        $this->assertStringContainsString('<a class="mh-bar__choice" href="'.self::LIST.'?search=ada&amp;planId=PlanPlanPlanPlanPlan01&amp;sort=-name" >Any</a>', $standing, 'Any clears the filter and keeps the rest.');
        $this->assertStringContainsString('href="'.self::LIST.'?search=ada&amp;standing=good&amp;planId=PlanPlanPlanPlanPlan01&amp;sort=-name" >Good standing</a>', $standing);
        $this->assertStringContainsString('href="'.self::LIST.'?search=ada&amp;standing=lapsed&amp;planId=PlanPlanPlanPlanPlan01&amp;sort=-name"  aria-current="true" >Lapsed</a>', $standing);
        $plan = self::menu($page, 'pill-planId');
        $this->assertStringContainsString('>Plan: Sample plan', $plan, 'A record reads by its name.');
        $this->assertStringContainsString('href="'.self::LIST.'?search=ada&amp;standing=lapsed&amp;sort=-name" >Any</a>', $plan);
        $suspended = self::menu($page, 'pill-suspended');
        $this->assertStringContainsString('<summary class="mh-pill" >Suspended', $suspended);
        $this->assertStringContainsString('href="'.self::LIST.'?search=ada&amp;standing=lapsed&amp;planId=PlanPlanPlanPlanPlan01&amp;sort=-name"  aria-current="true" >Any</a>', $suspended);
        $this->assertStringContainsString('href="'.self::LIST.'?search=ada&amp;standing=lapsed&amp;planId=PlanPlanPlanPlanPlan01&amp;suspended=yes&amp;sort=-name" >Yes</a>', $suspended);
        $this->assertStringContainsString('&amp;suspended=no&amp;sort=-name" >No</a>', $suspended);
        $this->assertStringNotContainsString('cursor=pageTwo&amp;', self::part($page, 'pills'), 'A choice starts the list again at its first page.');
        $this->assertStringNotContainsString('Apply', self::part($page, 'pills'), 'A choice applies at once.');
    }

    public function test_a_filter_under_add_filter_is_a_pill_while_it_is_set_and_clear_filters_keeps_the_search_and_the_order(): void
    {
        $this->holding(...self::SEES_ALL);
        $this->api->always('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER)]));
        $this->api->always('GET', '/api/v1/plans', 200, self::page([]));

        $page = (string) $this->get('/admin/people?search=ada&suspended=no&hasChatAccount=yes&sort=name')->assertOk()->getContent();

        $this->assertSame(['search' => 'ada', 'suspended' => 'false', 'hasChatAccount' => 'true', 'sort' => 'name'], $this->api->callsTo('GET', self::PEOPLE)[0]['query']);
        $this->assertStringContainsString('<summary class="mh-pill mh-pill--set"  aria-current="true" >Has a chat account: Yes', self::menu($page, 'pill-hasChatAccount'));
        $this->assertStringNotContainsString('more-hasChatAccount', $page);
        $this->assertStringContainsString('more-savedMethod', self::menu($page, 'addFilter'));
        $this->assertStringContainsString('<a class="btn btn-link mh-bar__clear" href="'.self::LIST.'?search=ada&amp;sort=name" data-testid="clearFilters">Clear filters</a>', $page);
        $this->assertMatchesRegularExpression('#<div class="mh-bar__filters mh-bar__filters--open" id="listBarFilters">#', $page, 'Filters that are set are drawn open on a phone.');
        $this->assertStringContainsString('2 on', $page);
    }

    public function test_a_filter_an_order_and_a_view_on_a_field_the_caller_is_not_shown_are_left_out(): void
    {
        $this->holding(PermissionKey::MembersPersonList, PermissionKey::MembersPersonView);
        $this->api->always('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER)]));

        $page = (string) $this->get('/admin/people')->assertOk()->getContent();

        foreach (['standing', 'planId', 'suspended'] as $field) {
            $this->assertStringNotContainsString('pill-'.$field, $page, 'The standing, the plan and suspension ask to see memberships.');
        }
        $this->assertStringNotContainsString('more-savedMethod', $page, 'The saved payment method asks to see payment methods.');
        $this->assertStringContainsString('data-testid="pill-hasSignIn"', $page);
        $this->assertStringContainsString('data-testid="listSearch"', $page);
        $views = self::menu($page, 'views');
        $this->assertStringContainsString('>No sign-in</a>', $views);
        $this->assertStringNotContainsString('>Lapsed</a>', $views, 'A view on a field the caller is not shown is left out.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/plans'));
    }

    public function test_a_caller_who_may_only_list_people_is_shown_no_field_to_filter_or_order_by(): void
    {
        $this->holding(PermissionKey::MembersPersonList);
        $this->api->always('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER)]));

        $bare = (string) $this->get('/admin/people')->assertOk()->getContent();

        foreach (['data-testid="listSearch"', 'data-testid="sort"', 'data-testid="views"', 'data-testid="pill-', 'data-testid="addFilter"'] as $part) {
            $this->assertStringNotContainsString($part, $bare);
        }
    }

    public function test_sort_is_a_menu_of_the_orders_each_a_link_and_the_button_says_the_order_chosen(): void
    {
        $this->holding(...self::SEES_ALL);
        $this->api->always('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER)]));
        $this->api->always('GET', '/api/v1/plans', 200, self::page([]));

        $sorted = self::menu((string) $this->get('/admin/people?standing=good&sort=-createdAt')->assertOk()->getContent(), 'sort');
        $plain = self::menu((string) $this->get('/admin/people')->assertOk()->getContent(), 'sort');

        $this->assertStringContainsString('<summary class="btn btn-outline-secondary">Sort: Newest record first', $sorted);
        $this->assertStringContainsString('href="'.self::LIST.'?standing=good" >Default</a>', $sorted);
        $this->assertStringContainsString('href="'.self::LIST.'?standing=good&amp;sort=name" >Name, A to Z</a>', $sorted);
        $this->assertStringContainsString('href="'.self::LIST.'?standing=good&amp;sort=-createdAt"  aria-current="true" >Newest record first</a>', $sorted);
        $this->assertStringContainsString('<summary class="btn btn-outline-secondary">Sort<', $plain);
        $this->assertStringContainsString('href="'.self::LIST.'"  aria-current="true" >Default</a>', $plain);
    }

    public function test_each_built_in_view_is_a_link_and_the_button_names_the_view_only_while_the_address_is_exactly_its_own(): void
    {
        $this->holding(...self::SEES_ALL);
        $this->api->always('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER)]));
        $this->api->always('GET', '/api/v1/plans', 200, self::page([]));

        $lapsed = self::menu((string) $this->get('/admin/people?standing=lapsed&cursor=pageTwo')->assertOk()->getContent(), 'views');
        $sorted = self::menu((string) $this->get('/admin/people?standing=lapsed&sort=name')->assertOk()->getContent(), 'views');

        $this->assertStringContainsString('<summary class="btn btn-outline-secondary">View: Lapsed', $lapsed, 'The page is no part of a view.');
        $this->assertStringContainsString('<p class="mh-bar__heading">Built-in</p>', $lapsed);
        foreach (['?standing=good" >Good standing', '?standing=grace" >In grace', '?standing=lapsed"  aria-current="true" >Lapsed', '?suspended=yes" >Suspended', '?hasSignIn=no" >No sign-in'] as $view) {
            $this->assertStringContainsString('<a class="mh-bar__choice" href="'.self::LIST.$view.'</a>', $lapsed);
        }
        $this->assertStringContainsString('<summary class="btn btn-outline-secondary">Views<', $sorted, 'An order beside the view is another list.');
        $this->assertStringNotContainsString('aria-current', $sorted);
    }

    public function test_a_rows_link_carries_the_lists_address_with_its_page(): void
    {
        $this->holding(...self::SEES_ALL);
        $this->api->always('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER, ['name' => 'Ada Sample'])]));
        $this->api->always('GET', '/api/v1/plans', 200, self::page([]));

        $page = $this->get('/admin/people?standing=lapsed&sort=-name&cursor=pageTwo&typo=1')->assertOk();

        $page->assertSee('<a href="http://localhost/admin/people/'.self::OTHER.'?from=%2Fadmin%2Fpeople%3Fstanding%3Dlapsed%26sort%3D-name%26cursor%3DpageTwo">Ada Sample</a>', false);
    }

    public function test_export_and_saved_views_are_drawn_disabled_for_a_person_without_their_permission(): void
    {
        $this->holding(PermissionKey::MembersPersonList);
        $this->api->always('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER)]));

        $page = $this->get('/admin/people')->assertOk();

        $page->assertSee('<button type="button" class="btn btn-outline-secondary" disabled title="'.ListBars::NO_PERMISSION.'" data-testid="savedViews">Saved views<span class="visually-hidden">, '.ListBars::NO_PERMISSION.'</span></button>', false);
        $page->assertSee('disabled title="'.ListBars::NO_PERMISSION.'" data-testid="saveView">Save view', false);
        $page->assertSee('disabled title="'.ListBars::NO_PERMISSION.'" data-testid="exportForm">Export', false);
        $page->assertDontSee('action="http://localhost/admin/reports/peopleList/export"', false);
    }

    public function test_with_script_off_every_menu_is_a_details_element_whose_choices_are_links_and_nothing_is_inline(): void
    {
        $this->holding(...self::SEES_ALL);
        $this->api->always('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER)]));
        $this->api->always('GET', '/api/v1/plans', 200, self::page([self::plan('PlanPlanPlanPlanPlan01')]));

        $response = $this->get('/admin/people?standing=good');
        $bar = self::part((string) $response->getContent(), 'bar');

        $this->assertSame(substr_count($bar, '<details '), substr_count($bar, '<summary'), 'Each menu opens with its summary.');
        $this->assertSame(7, substr_count($bar, '<details class="mh-bar__menu"'), 'Views, Sort, the four pills and Add filter.');
        $this->assertDoesNotMatchRegularExpression('#<(button|input)[^>]*data-mh#', $bar);
        $this->assertSame(1, substr_count($bar, '<form method="get"'), 'The one form is the search, a GET to the list.');
        $this->assertStringContainsString('href="#listBarFilters" data-testid="filtersOpen"', $bar, 'Filters opens the row on a phone as the address\'s target.');
        self::assertNothingInline($response);
    }

    public function test_a_range_of_days_and_text_are_a_small_form_with_apply_that_sends_the_rest_of_the_query(): void
    {
        $this->holding(PermissionKey::MembersPersonList);
        $list = new ListDeclaration('admin.people.index', 'listPeople', filters: [
            ListFilter::days('createdFrom', 'createdBefore', 'Created')->shownFromStart(),
            ListFilter::text('note', 'Note'),
        ]);

        $bar = app(ListBars::class)->bar($list, ListReader::read($list, ['createdFrom' => '2001-02-03', 'createdBefore' => 'soon', 'note' => 'x']));
        $html = Blade::render('<x-list-bar :bar="$bar" label="Things" />', ['bar' => $bar]);

        $days = self::menu($html, 'pill-createdFrom');
        $this->assertStringContainsString('>Created: from 3 Feb 2001', $days, 'A day that is not one is dropped.');
        $this->assertMatchesRegularExpression('#<input type="date" class="form-control" id="bar-createdFrom" name="createdFrom" value="2001-02-03">#', $days);
        $this->assertMatchesRegularExpression('#<input type="date" class="form-control" id="bar-createdBefore" name="createdBefore" value="">#', $days);
        $this->assertStringContainsString('<input type="hidden" name="note" value="x">', $days);
        $this->assertStringContainsString('Apply</button>', $days);
        $this->assertStringContainsString('href="'.self::LIST.'?note=x">Any</a>', $days);
        $text = self::menu($html, 'pill-note');
        $this->assertStringContainsString('>Note: x', $text, 'A set filter under Add filter is a pill.');
        $this->assertMatchesRegularExpression('#<input type="text" class="form-control" id="bar-note" name="note" value="x">#', $text);
    }

    public function test_the_persons_page_steps_through_the_list_with_the_same_filters_and_order_and_shows_its_place_and_the_way_back(): void
    {
        $this->openablePerson();
        $this->api->answer('GET', self::PEOPLE.'/'.self::OTHER.'/neighbors', 200, self::neighbors(['id' => self::THIRD, 'name' => 'Before Sample'], null, 12, 143));
        $from = '/admin/people?standing=lapsed&sort=-name&cursor=pageTwo';

        $page = $this->get('/admin/people/'.self::OTHER.'?from='.rawurlencode($from))->assertOk();

        $this->assertSame(['standing' => 'lapsed', 'sort' => '-name'], $this->api->callsTo('GET', self::PEOPLE.'/'.self::OTHER.'/neighbors')[0]['query'], 'The neighbors are asked with the list\'s filters and order and no page.');
        $steps = self::part((string) $page->getContent(), 'stepping');
        $this->assertStringContainsString('<a class="mh-steps__back" href="'.e($from).'" data-testid="backToList">', $steps, 'The way back is the address as it stands, its page included.');
        $this->assertStringContainsString('Back to the list</a>', $steps);
        $this->assertStringContainsString('href="http://localhost/admin/people/'.self::THIRD.'?from='.rawurlencode($from).'" rel="prev" data-testid="previous">Previous<span class="visually-hidden">: Before Sample</span>', $steps);
        $this->assertStringContainsString('<span class="btn btn-outline-secondary btn-sm disabled" aria-disabled="true" data-testid="next">Next</span>', $steps, 'At the end Next is greyed words.');
        $this->assertStringContainsString('<span class="mh-steps__place" data-testid="place">12 of 143</span>', $steps);
        self::assertNothingInline($page);
    }

    public function test_past_the_counts_limit_the_place_says_more_than_and_a_person_no_longer_in_the_list_says_so(): void
    {
        $this->openablePerson();
        $this->api->answer('GET', self::PEOPLE.'/'.self::OTHER.'/neighbors', 200, self::neighbors(null, ['id' => self::THIRD, 'name' => 'After Sample'], 7, 10000, true));
        $this->api->answer('GET', self::PEOPLE.'/'.self::OTHER.'/neighbors', 200, self::neighbors(null, ['id' => self::THIRD, 'name' => 'After Sample'], 3, 9, false, false));

        $many = (string) $this->get('/admin/people/'.self::OTHER.'?from=%2Fadmin%2Fpeople')->getContent();
        $gone = (string) $this->get('/admin/people/'.self::OTHER.'?from=%2Fadmin%2Fpeople%3Fsuspended%3Dno')->getContent();

        $this->assertStringContainsString('>7 of more than 10,000</span>', $many);
        $this->assertStringContainsString('<span class="btn btn-outline-secondary btn-sm disabled" aria-disabled="true" data-testid="previous">Previous</span>', $many);
        $this->assertStringContainsString('>No longer in this list.</span>', $gone);
        $this->assertStringContainsString('rel="next" data-testid="next">Next', $gone);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function addressesNotChecked(): array
    {
        return [
            'with a scheme and a host' => ['https://elsewhere.example/admin/people'],
            'with a host and no scheme' => ['//elsewhere.example/admin/people'],
            'with a scheme and no host' => ['javascript:alert(1)'],
            'not a path' => ['admin/people'],
            'a path that is no registered list' => ['/admin/invoices?state=open'],
            'a page of a person, not the list' => ['/admin/people/'.self::THIRD],
            'longer than 1,000 characters' => ['/admin/people?search='.str_repeat('a', 990)],
            'with a backslash' => ['/\\elsewhere.example/admin/people'],
        ];
    }

    #[DataProvider('addressesNotChecked')]
    public function test_a_carried_address_that_fails_a_check_draws_no_way_to_step_and_calls_nothing(string $address): void
    {
        $this->openablePerson();

        $page = $this->get('/admin/people/'.self::OTHER.'?from='.rawurlencode($address))->assertOk();

        $page->assertDontSee('data-testid="stepping"', false);
        $this->assertSame([], $this->api->callsTo('GET', self::PEOPLE.'/'.self::OTHER.'/neighbors'));
    }

    public function test_where_the_neighbors_are_refused_the_page_is_drawn_with_no_way_to_step(): void
    {
        $this->openablePerson();
        $this->api->answer('GET', self::PEOPLE.'/'.self::OTHER.'/neighbors', 403, self::refusal('permissionMissing', 'You may not list people.'));

        $this->get('/admin/people/'.self::OTHER.'?from=%2Fadmin%2Fpeople')->assertOk()->assertDontSee('data-testid="stepping"', false);
    }

    /**
     * Sign in a person who may list and read people, and script the person's page's reads.
     */
    private function openablePerson(): void
    {
        $this->holding(PermissionKey::MembersPersonList, PermissionKey::MembersPersonView, PermissionKey::MembersMembershipView);
        $this->api->always('GET', self::PEOPLE.'/'.self::OTHER, 200, self::person(self::OTHER, ['roles' => [], 'memberships' => []]));
    }

    /**
     * The answer of readPersonNeighbors.
     *
     * @param  ?array{id: string, name: string}  $previous  The person before.
     * @param  ?array{id: string, name: string}  $next  The person after.
     * @param  int  $place  The person's place.
     * @param  int  $total  The total.
     * @param  bool  $more  Whether the total is more than was counted.
     * @param  bool  $inList  Whether the person is in the list.
     * @return array<string, mixed>
     */
    private static function neighbors(?array $previous, ?array $next, int $place, int $total, bool $more = false, bool $inList = true): array
    {
        return ['previous' => $previous, 'next' => $next, 'place' => $place, 'total' => $total, 'totalIsMore' => $more, 'inList' => $inList];
    }

    /**
     * One part of the page: the bar, its row of pills, or the stepping part.
     *
     * @param  string  $html  The page.
     * @param  string  $part  `bar`, `pills` or `stepping`.
     */
    private static function part(string $html, string $part): string
    {
        $pattern = match ($part) {
            'bar' => '#<div class="mh-bar[^"]*" data-testid="listBar">.*?<div class="card">#s',
            'pills' => '#<div class="mh-bar__pills".*?(?=<div class="card">)#s',
            default => '#<nav class="mh-steps[^"]*"[^>]*data-testid="stepping">.*?</nav>#s',
        };
        self::assertSame(1, preg_match($pattern, $html, $found), 'The page draws its '.$part.'.');

        return $found[0] ?? '';
    }

    /**
     * One menu of the bar, by its test id.
     *
     * @param  string  $html  The page.
     * @param  string  $testId  The menu's test id.
     */
    private static function menu(string $html, string $testId): string
    {
        self::assertSame(1, preg_match('#<details class="mh-bar__menu" data-testid="'.preg_quote($testId, '#').'">.*?</details>#s', $html, $found), 'The bar draws '.$testId.'.');

        return $found[0] ?? '';
    }
}
