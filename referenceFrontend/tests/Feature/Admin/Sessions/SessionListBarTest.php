<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Sessions;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Sessions\ManagedSessionList;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Admin\PlaceScreensTest;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The list of sessions on the list's bar (docs/design.md ADM-1, R559, W-39, W-54), with the client faked:
 * the list's declaration; Status, Category and Meets on the bar from the start, the rest under Add
 * filter, sent by one Apply; the search first on the bar, sent with the filters and to a session's
 * neighbors; a record's choices, and one refused offering only Any; Meets reading "To"
 * and sent as the operation takes it; the built-in views in Views beside the saved views of the list's
 * report, with Save as new view, and Export in the header; a mended address; the home's shortcut; and a session's page stepping through the list it was
 * opened from, or drawing Back alone.
 */
final class SessionListBarTest extends SessionsScreenTestCase
{
    /** The list's address. */
    private const string LIST = 'http://localhost/admin/sessions';

    /** Every permission the list's record choices ask. */
    private const array SEES_ALL = [PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsProgramView, PermissionKey::AccessAreaView];

    public function test_the_events_screen_registers_its_lists_declaration_with_its_report_its_search_and_no_order(): void
    {
        $list = app(ListRegistry::class)->named(ManagedSessionList::ROUTE, ManagedSessionList::OPERATION);

        $this->assertEquals(ManagedSessionList::declaration(), $list);
        $this->assertSame(['listSessions', ManagedSessionList::class, 'managedEventList', ['search', 'Name'], []], [$list->operation, $list->neighbors, $list->report, [$list->search?->field, $list->search?->label], $list->orders]);
        $this->assertSame(
            [['state', 'Status', true], ['categoryId', 'Category', true], ['from', 'Meets', true], ['audience', 'Who it is for', false], ['registration', 'Registration', false], ['programId', 'Program', false], ['areaId', 'Area', false], ['needsTeacher', 'Needs a teacher', false], ['firstOfRunId', 'One run', false]],
            array_map(static fn (ListFilter $filter): array => [$filter->field, $filter->label, $filter->shown], $list->filters),
        );
        $this->assertSame(['from', 'until', 'datePreset', 'audience', 'registration', 'programId', 'areaId', 'needsTeacher', 'firstOfRunId'], array_slice($list->filterFields(), 2));
        $this->assertSame('search', $list->fields()[0] ?? null, 'The search is the first field of the address.');
        foreach ($list->filters as $filter) {
            $this->assertSame($filter->field === ManagedSessionList::RUN ? ['readSessionNeighbors'] : [], $filter->shownWith, 'The contract names a permission on the run alone.');
        }
    }

    public function test_a_published_session_that_has_ended_reads_ended_and_rows_that_read_the_same_draw_no_registration_column(): void
    {
        $this->scriptBar();
        $ended = self::managed(['state' => 'published'], ['id' => 'Evennt02', 'etag' => '"r56e28a99d819156ac7dcf9a2e054da14"', 'title' => 'A past class', 'over' => true]);
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([self::managed(), $ended]));

        $same = (string) $this->get('/admin/sessions')->assertOk()->getContent();

        preg_match_all('#data-testid="eventStatus"[^>]*>\s*<span[^>]*>([^<]*)<#', $same, $statuses);
        $this->assertSame(['Draft', 'Ended'], array_map('trim', $statuses[1]), 'A published session that has ended reads Ended.');
        $this->assertStringNotContainsString('<td data-minor="" data-label="Registration">', $same, 'Every row reads the same, so the column is not drawn.');
    }

    public function test_the_registration_column_is_drawn_where_rows_differ_and_its_filter_is_asked_of_the_api(): void
    {
        $this->scriptBar();
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([self::managed(), self::managed(session: ['id' => 'Evennt03', 'etag' => '"r56e28a99d819156ac7dcf9a2e054da15"', 'title' => 'A drop-in', 'registration' => 'none'])]));
        $differ = $this->get('/admin/sessions')->assertOk();

        $differ->assertSee('<td data-minor="" data-label="Registration">Required: people register here</td>', false)->assertSee('<td data-minor="" data-label="Registration">Not needed: just show up</td>', false);
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([]));
        $this->get('/admin/sessions?registration=none')->assertOk();
        $this->assertSame('none', array_last($this->api->callsTo('GET', '/api/v1/sessions'))['query']['registration'] ?? null, 'The Registration filter is asked of the API.');
    }

    public function test_status_category_and_meets_are_on_the_bar_from_the_start_not_set_and_the_page_calls_what_it_needs_and_no_catalogue(): void
    {
        $this->scriptBar();
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([self::managed(), self::managed(['state' => 'private'], ['id' => 'Evennt02', 'etag' => '"r56e28a99d819156ac7dcf9a2e054da14"', 'title' => 'A private booking'])]));

        $html = (string) $this->get('/admin/sessions')->assertOk()->getContent();

        $this->assertSame([['datePreset' => 'thisMonth', 'state' => 'draft,published,private,canceled', 'returnTotalSize' => 'true']], array_column($this->api->callsTo('GET', '/api/v1/sessions'), 'query'), 'With no days set the list opens on this month; nothing else narrows it that its address does not say: every state.');
        $this->assertStringContainsString('Safety class one', $html, 'A draft is listed.');
        $this->assertStringContainsString('A private booking', $html, 'A private session is listed.');
        foreach (['/api/v1/categories', '/api/v1/programs', '/api/v1/areas'] as $catalogue) {
            $this->assertSame([], $this->api->callsTo('GET', $catalogue), 'A filter\'s choices are fetched when its pill is opened, not when the page opens.');
        }
        $this->assertSame([['reportKey' => 'managedEventList', 'mine' => 'false', 'limit' => '200']], array_column($this->api->callsTo('GET', '/api/v1/savedViews'), 'query'), 'The saved views of the list\'s report are read.');
        $form = self::between($html, '<form method="get" action="'.self::LIST.'"', '</form>');
        foreach (['state' => 'Status', 'categoryId' => 'Category', 'from' => 'Meets'] as $field => $label) {
            $this->assertMatchesRegularExpression('#data-testid="pill-'.$field.'".*?<summary class="btn mh-btn--soft mh-pill">'.$label.'<#s', $form, $label.' is shown, not set.');
        }
        $this->assertLessThan(strpos($form, 'pill-categoryId'), strpos($form, 'pill-state'));
        $this->assertLessThan(strpos($form, 'pill-from'), strpos($form, 'pill-categoryId'));
        $this->assertMatchesRegularExpression('#name="state" value="draft"\s*>\s*<span>Draft</span>#', $form, 'Status in the words of sessions.');
        $this->assertStringContainsString('data-mh-choices-from="'.e(route('admin.listViews.choices', ['from' => '/admin/sessions', 'field' => 'categoryId'])).'"', $form, 'Category fetches its choices when opened.');
        $this->assertStringContainsString('data-testid="showChoices-categoryId"', $form);
        foreach (['audience', 'programId', 'areaId', 'needsTeacher'] as $field) {
            $this->assertStringContainsString('data-testid="more-'.$field.'"', self::between($form, 'data-testid="addFilter"', 'data-testid="apply"'), $field.' is under Add filter.');
        }
        $this->assertLessThan(strpos($form, 'pill-state'), strpos($form, 'data-testid="listSearch"'), 'The search is first on the bar.');
        foreach (['data-testid="sort"', 'data-testid="clearAll"', 'data-testid="stateChips"', 'data-testid="categoryChips"', 'data-testid="days"', 'Show every day', 'The next page'] as $none) {
            $this->assertStringNotContainsString($none, $html, 'No order, nothing to clear, and none of the old chips or lines.');
        }
        $this->assertStringContainsString('<script src="/assets/listBar.js?v=', $html);
        $this->assertStringContainsString('href="http://localhost/admin/sessions/'.self::EVENT.'?from='.urlencode('/admin/sessions').'" data-testid="eventLink"', $html, 'A row carries the list\'s address.');
    }

    public function test_a_record_filter_offers_the_apis_records_and_one_whose_read_is_refused_offers_only_any(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsProgramView, PermissionKey::EventsProgramMineView);
        $this->api->fallback('GET', '/api/v1/categories', 200, A::list([['id' => self::CATEGORY, 'etag' => '"rf66b37894f84a8049fef3ed799bdec0e"', 'name' => 'Sample category', 'comingSessionCount' => 0]]));
        $this->api->fallback('GET', '/api/v1/programs', 403, A::refusal('permissionMissing', 'You may not see programs.', [], 'events.program.view'));
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([]));

        $html = (string) $this->get('/admin/sessions?categoryId='.self::CATEGORY)->assertOk()->getContent();

        $this->assertStringContainsString('>Category: Sample category', self::between($html, 'data-testid="pill-categoryId"', '</details>'), 'A record reads by its name.');
        $program = self::between($html, 'data-testid="more-programId"', 'data-mh-bar-remove');
        $this->assertMatchesRegularExpression('#name="programId" value=""\s*checked>\s*<span>Any</span>#', $program);
        $this->assertSame(1, substr_count($program, 'name="programId"'), 'A read refused offers Any alone.');
        $this->assertSame(1, substr_count(self::between($html, 'data-testid="more-areaId"', 'data-mh-bar-remove'), 'name="areaId"'), 'Without the permission to see areas, Any alone.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/areas'), 'Areas are not asked of a person who may not see them.');
    }

    public function test_meets_reads_to_and_is_sent_as_the_operation_takes_it(): void
    {
        $this->travelTo(new \DateTimeImmutable('2030-01-15T12:00:00Z'));
        $this->scriptBar();
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([]));

        $html = (string) $this->get('/admin/sessions?from=2030-01-03&until=2030-01-09')->assertOk()->getContent();

        $this->assertSame(['from' => '2030-01-03', 'until' => '2030-01-09', 'state' => 'draft,published,private,canceled', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/sessions')[0]['query'], 'Each a day, the last included.');
        $meets = self::between($html, 'data-testid="pill-from"', '</details>');
        $this->assertStringContainsString('>Meets: Jan 3 – Jan 9<', $meets);
        $this->assertMatchesRegularExpression('#<label class="form-label" for="bar-until">To</label>#', $meets);
    }

    public function test_a_filter_under_add_filter_is_sent_by_apply_and_drawn_as_a_pill(): void
    {
        $this->scriptBar();
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([]));

        $html = (string) $this->get('/admin/sessions?audience=members&programId='.self::PROGRAM.'&areaId='.A::id('areaOne').'&needsTeacher=yes')->assertOk()->getContent();

        $this->assertSame(['datePreset' => 'thisMonth', 'state' => 'draft,published,private,canceled', 'audience' => 'members', 'programId' => self::PROGRAM, 'areaId' => A::id('areaOne'), 'needsTeacher' => 'true', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/sessions')[0]['query']);
        $this->assertStringContainsString('>Program: Sample program', self::between($html, 'data-testid="pill-programId"', '</details>'));
        $this->assertStringContainsString('>Area: Area one', self::between($html, 'data-testid="pill-areaId"', '</details>'));
        $this->assertStringContainsString('>Needs a teacher: Yes', self::between($html, 'data-testid="pill-needsTeacher"', '</details>'));
        $this->assertStringContainsString('href="'.self::LIST.'" data-mh-tour-target="barClearAll" data-mh-target="listBar listResults" data-testid="clearAll"', $html);
    }

    public function test_the_search_is_sent_with_the_filters_and_drawn_in_its_box(): void
    {
        $this->scriptBar();
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([]));

        $html = (string) $this->get('/admin/sessions?search=Laser+night&needsTeacher=yes')->assertOk()->getContent();

        $this->assertSame(['datePreset' => 'thisMonth', 'state' => 'draft,published,private,canceled', 'needsTeacher' => 'true', 'search' => 'Laser night', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/sessions')[0]['query']);
        $this->assertMatchesRegularExpression('#<input type="search" class="form-control" id="bar-search" name="search" value="Laser night" placeholder="Name"#', self::between($html, 'data-testid="listSearch"', '</div>'));
    }

    public function test_views_holds_the_built_in_views_and_the_saved_ones_and_the_button_names_the_view_open(): void
    {
        $this->scriptBar();
        $this->api->fallback('GET', '/api/v1/sessions', 200, A::list([]));

        $plain = (string) $this->get('/admin/sessions')->assertOk()->getContent();
        $drafts = (string) $this->get('/admin/sessions?state=draft')->assertOk()->getContent();
        $teacher = (string) $this->get('/admin/sessions?needsTeacher=yes&view=built-in-needs-a-teacher')->assertOk()->getContent();

        $views = self::between($plain, 'data-testid="views"', '</details>');
        $this->assertStringContainsString('<summary class="btn mh-btn--soft">Views<', $views);
        $at = 0;
        foreach (['?state=draft&amp;view=built-in-drafts">Drafts', '?state=private&amp;view=built-in-private">Private', '?state=canceled&amp;view=built-in-canceled">Canceled', '?needsTeacher=yes&amp;view=built-in-needs-a-teacher">Needs a teacher'] as $view) {
            $found = strpos($views, '<a class="dropdown-item" href="'.self::LIST.str_replace('">', '" data-mh-target="listBar listResults" aria-describedby="listBarBuiltIn">', $view).'<span class="mh-bar__builtIn" title="Built-in view.');
            $this->assertNotFalse($found, $view);
            $this->assertGreaterThan($at, $found, 'In the order declared.');
            $at = $found;
        }
        foreach (['noSavedViews', 'saveAsNewView'] as $drawn) {
            $this->assertStringContainsString($drawn, $plain, 'This list keeps saved views of its report.');
        }
        $this->assertStringNotContainsString('data-testid="exportForm"', $plain, 'No list is exported from its page.');
        $this->assertStringContainsString('<summary class="btn mh-btn--soft">View: Drafts<', $drafts);
        $this->assertStringContainsString('<summary class="btn mh-btn--soft">View: Needs a teacher<', $teacher);
    }

    public function test_an_address_the_reader_mends_is_answered_with_a_redirect_before_anything_is_read(): void
    {
        $this->holding(...self::SEES_ALL);

        $this->get('/admin/sessions?state=lost&needsTeacher=maybe&from=notADay&categoryId=&cursor=&bogus=1')->assertStatus(303)->assertRedirect(self::LIST);
        $this->get('/admin/sessions?state=draft&savedViewId='.A::id('mine'))->assertStatus(303)->assertRedirect(self::LIST.'?state=draft');

        foreach (['/api/v1/sessions', '/api/v1/categories', '/api/v1/programs', '/api/v1/areas'] as $path) {
            $this->assertSame([], $this->api->callsTo('GET', $path), 'Nothing is read before the address is mended: '.$path);
        }
    }

    public function test_the_homes_shortcut_opens_the_list_with_meets_set_to_today(): void
    {
        $this->scriptBar();
        $this->api->respond('GET', '/api/v1/taskLists', 200, A::list([]));
        $today = (new \DateTimeImmutable('now', new \DateTimeZone(self::ZONE)))->format('Y-m-d');

        $home = (string) $this->get('/admin')->assertOk()->getContent();
        $this->assertStringContainsString('href="'.self::LIST.'?from='.$today.'&amp;until='.$today.'"', $home);

        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([]));
        $html = (string) $this->get('/admin/sessions?from='.$today.'&until='.$today)->assertOk()->getContent();

        $this->assertSame(['from' => $today, 'until' => $today, 'state' => 'draft,published,private,canceled', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/sessions')[0]['query']);
        $shown = (new \DateTimeImmutable($today))->format('M j');
        $this->assertStringContainsString('>Meets: '.$shown.'<', self::between($html, 'data-testid="pill-from"', '</details>'));
    }

    public function test_an_events_page_opened_from_the_list_steps_through_it_with_the_same_filters_above_its_head(): void
    {
        $this->scriptBar();
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed());
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT.'/neighbors', 200, [
            'etag' => '"rf3bc321ade091197facebffa883f5a44"',
            'previous' => ['id' => A::id('before'), 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => 'Open night'], 'next' => null,
            'place' => 3, 'totalSize' => 12, 'totalSizeIsMore' => false, 'inList' => true,
        ]);
        $from = '/admin/sessions?search=night&state=draft&from=2030-01-03&until=2030-01-09&needsTeacher=yes&view=built-in-drafts&cursor=pageTwo';

        $html = (string) $this->get('/admin/sessions/'.self::EVENT.'?from='.rawurlencode($from))->assertOk()->getContent();

        $this->assertSame(['from' => '2030-01-03', 'until' => '2030-01-09', 'state' => 'draft', 'needsTeacher' => 'true', 'search' => 'night'], $this->api->callsTo('GET', '/api/v1/sessions/'.self::EVENT.'/neighbors')[0]['query'], 'The neighbors are asked with the list\'s search and filters and no page.');
        $steps = self::between($html, 'data-testid="stepping"', '</nav>');
        $this->assertStringContainsString('href="'.e($from).'" title="Back to the list" data-testid="back"', $steps, 'Back to the list as it stands.');
        $this->assertStringContainsString('href="http://localhost/admin/sessions/'.A::id('before').'?from='.rawurlencode($from).'" rel="prev"', $steps);
        $this->assertStringContainsString('Previous result: Open night', $steps);
        $this->assertStringContainsString('<span class="btn btn-outline-secondary disabled" aria-disabled="true" title="Next result" data-testid="next">', $steps, 'At the end Next is drawn disabled.');
        $this->assertStringContainsString('data-testid="place">3 of 12</span>', $steps);
        $this->assertLessThan(strpos($html, '<h1 class="page-title">Safety class one, '), strpos($html, 'data-testid="stepping"'), 'The stepping stands above the session\'s head.');
        $this->assertStringNotContainsString('mh-page-header__back', $html, 'Back is the page\'s one way back.');
    }

    public function test_an_events_page_opened_from_a_search_steps_through_the_search_and_draws_no_place(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed());
        $path = '/api/v1/searchGroups/sessions/results/'.self::EVENT.'/neighbors';
        $this->api->respond('GET', $path, 200, ['etag' => '"r51158db3fe130aac893762edc657f952"', 'previous' => null, 'next' => ['id' => A::id('after'), 'etag' => '"rdb6b7965eb9894b67576ffcac7cb0352"', 'name' => 'Late night'], 'place' => null, 'totalSize' => null, 'totalSizeIsMore' => false, 'inList' => true]);
        $from = '/admin/search/sessions?search=night';

        $html = (string) $this->get('/admin/sessions/'.self::EVENT.'?from='.rawurlencode($from).'&at=1')->assertOk()->getContent();

        $this->assertSame(['search' => 'night', 'at' => '1'], $this->api->callsTo('GET', $path)[0]['query']);
        $steps = self::between($html, 'data-testid="stepping"', '</nav>');
        $this->assertStringContainsString('href="'.e($from).'" title="Back to the list" data-testid="back"', $steps);
        $this->assertStringContainsString('href="http://localhost/admin/sessions/'.A::id('after').'?from='.rawurlencode($from).'&amp;at=2" rel="next"', $steps);
        $this->assertStringContainsString('<span class="btn btn-outline-secondary disabled" aria-disabled="true" title="Previous result" data-testid="previous">', $steps);
        $this->assertStringNotContainsString('data-testid="place"', $steps);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/sessions/'.self::EVENT.'/neighbors'), 'The list\'s read is not asked.');
    }

    public function test_an_event_no_longer_in_its_list_says_so(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['state' => 'published']));
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT.'/neighbors', 200, ['etag' => '"r51158db3fe130aac893762edc657f952"', 'previous' => null, 'next' => null, 'place' => null, 'totalSize' => 4, 'totalSizeIsMore' => false, 'inList' => false]);

        $this->get('/admin/sessions/'.self::EVENT.'?from='.rawurlencode('/admin/sessions?state=draft'))->assertSee('<span class="mh-steps__place" data-testid="place">No longer in this list.</span>', false);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function addressesNotTheList(): array
    {
        return [
            'none' => [''],
            'another site' => ['?from='.urlencode('https://elsewhere.example/admin/sessions?state=draft')],
            'another list' => ['?from='.urlencode('/admin/people?status=lapsed')],
        ];
    }

    #[DataProvider('addressesNotTheList')]
    public function test_an_events_page_opened_another_way_draws_back_alone_to_the_list_with_nothing_set(string $query): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed());

        $html = (string) $this->get('/admin/sessions/'.self::EVENT.$query)->assertOk()->getContent();

        $steps = self::between($html, 'data-testid="stepping"', '</nav>');
        $this->assertStringContainsString('aria-label="Back to the list"', $html);
        $this->assertStringContainsString('<a class="btn btn-outline-primary" href="'.self::LIST.'" title="Back to the list" data-testid="back">', $steps);
        $this->assertStringNotContainsString('data-testid="previous"', $steps);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/sessions/'.self::EVENT.'/neighbors'), 'An address that is not this list\'s is not read.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.self::EVENT.'/neighbors'));
    }

    public function test_the_tour_of_the_bar_is_drawn_and_leaves_out_what_this_bar_does_not_draw(): void
    {
        $this->scriptBar();
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([]));

        $html = (string) $this->get('/admin/sessions')->assertOk()->getContent();

        $this->assertStringContainsString('data-mh-tour="listBar"', $html);
        foreach (['barViews', 'barSearch', 'barFilter', 'barAddFilter', 'barApply'] as $drawn) {
            $this->assertStringContainsString('data-mh-tour-target="'.$drawn.'"', $html, $drawn.' is lit on this bar.');
        }
        foreach (['barSort', 'barClearAll'] as $notDrawn) {
            $this->assertStringNotContainsString('data-mh-tour-target="'.$notDrawn.'"', $html, 'This bar draws no '.$notDrawn.', so its step is left out where the tour runs.');
        }
        $this->assertSame(8, substr_count($html, '<li data-mh-tour-step data-mh-tour-for="bar'), 'A step for Save view, which this list has.');
        $this->assertStringContainsString('<span data-mh-tour-title>Views</span> <span data-mh-tour-text>A view is a set of filters and an order. The built-in views come first, then yours and the ones others share.</span>', $html);
    }

    /**
     * Sign in a person who sees every field of the list, and script the three reads of its record choices:
     * one category, one program and one area.
     */
    private function scriptBar(): void
    {
        $this->holding(...self::SEES_ALL);
        $this->api->fallback('GET', '/api/v1/categories', 200, A::list([['id' => self::CATEGORY, 'etag' => '"rf66b37894f84a8049fef3ed799bdec0e"', 'name' => 'Sample category', 'comingSessionCount' => 0]]));
        $this->api->fallback('GET', '/api/v1/programs', 200, A::list([self::program(self::PROGRAM, 'Sample program')]));
        $this->api->fallback('GET', '/api/v1/areas', 200, A::list([PlaceScreensTest::area('areaOne', 'Area one')]));
    }

    /**
     * The part of a page from one string to the next after it.
     *
     * @param  string  $html  The page.
     * @param  string  $from  Where the part starts.
     * @param  string  $to  Where it ends.
     */
    private static function between(string $html, string $from, string $to): string
    {
        $start = strpos($html, $from);
        self::assertNotFalse($start, 'The page draws '.$from.'.');
        $end = strpos($html, $to, $start + strlen($from));
        self::assertNotFalse($end, 'The page draws '.$to.' after '.$from.'.');

        return substr($html, $start, $end - $start);
    }
}
