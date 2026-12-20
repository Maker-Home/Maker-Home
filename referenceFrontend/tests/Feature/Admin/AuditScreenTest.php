<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Audit\AuditList;
use App\Support\Admin\Lists\ListBar;
use App\Support\Admin\Lists\ListRegistry;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The audit trail's screen (docs/design.md AUD-7, ADM-1) through the whole frontend, the API
 * answering as the contract describes listAuditEntries: the list drawn from what it declares, under the
 * list's bar, with Entry type and When shown from the start and the other filters under Add filter, each
 * day sent as the moment it begins, a link that sets a filter drawing its pill, the built-in views, a
 * mended address, Export in the header, a refusal above the entries, and each entry with who did it,
 * through what, from where and each change as its class allows.
 */
final class AuditScreenTest extends AdminScreenTestCase
{
    /** The permission that opens the audit trail. */
    private const string VIEW = 'system.auditEntry.view';

    /** The organization's time zone in the tests of days, so a day and the moment it begins differ. */
    private const string ZONE = 'America/New_York';

    public function test_the_audit_screen_registers_its_lists_declaration(): void
    {
        $this->assertEquals(AuditList::declaration(), app(ListRegistry::class)->named(AuditList::ROUTE, AuditList::OPERATION));
    }

    public function test_each_entry_shows_who_through_what_from_where_and_each_change_as_its_class_allows(): void
    {
        $this->signInHolding([self::VIEW]);
        $this->api->respond('GET', '/api/v1/auditTransactions', 200, self::entries([self::entry()], 'nextEntries'));

        $response = $this->get('/admin/audit');

        self::assertAdminPage($response);
        $person = A::id('actor');
        $record = A::id('record');
        $response->assertSee('>Change</span>', false)->assertSee('<code>'.$person.'</code>', false);
        $response->assertSee('<div class="small text-secondary" data-testid="auditCredential">Signed in</div>', false)->assertDontSee('limited to everything');
        $response->assertSee('href="http://localhost/admin/audit?operationId=changePersonName" data-mh-target="listBar listResults">Change person name</a>', false)->assertDontSee('>changePersonName<', false);
        $response->assertSeeInOrder(['Change person name', 'Person', '<code>'.$record.'</code>'], false);
        $this->assertSame([
            'Name Old Name → New Name',
            'Second factor changed (a secret, never recorded)',
            'Date of birth 1990-01-02 → 1990-02-01 (sensitive)',
            'Phone changed (the values were removed, or you do not have permission to see them)',
        ], self::changeItems((string) $response->getContent()), 'Each change is drawn as its audit class allows, and a sensitive one with its values gone does not read as empty to empty.');
        $this->assertSame(['4 changes'], self::summaries((string) $response->getContent()), 'The changes are folded under the entry, and the fold says how many it holds.');
        $response->assertSee('<td data-testid="auditFrom" data-label="From">198.51.100.7</td>', false);
        $response->assertDontSee('192.0.2.10')->assertDontSee('frontendKey');
        $response->assertSeeInOrder(['<details data-testid="auditChanges">', '<a href="http://localhost/admin/audit?requestId='.A::id('request').'" data-mh-target="listBar listResults">Everything done in the same step</a>', '</details>'], false);
        $response->assertSee('href="http://localhost/admin/audit?actorPersonId='.$person.'"', false);
        $response->assertSee('href="http://localhost/admin/audit?recordType=person&amp;recordId='.$record.'"', false);
        $response->assertSee('href="http://localhost/admin/audit?cursor=nextEntries"', false);
    }

    public function test_a_link_to_a_records_or_a_persons_history_sends_no_done_by_and_the_others_keep_it(): void
    {
        $this->signInHolding([self::VIEW]);
        $this->api->respond('GET', '/api/v1/auditTransactions', 200, self::entries([self::entry()]));

        $response = $this->get('/admin/audit?doneBy=system')->assertOk();

        $response->assertSee('href="http://localhost/admin/audit?actorPersonId='.A::id('actor').'"', false);
        $response->assertSee('href="http://localhost/admin/audit?recordType=person&amp;recordId='.A::id('record').'"', false);
        $response->assertSee('href="http://localhost/admin/audit?operationId=changePersonName&amp;doneBy=system"', false);
    }

    public function test_a_database_migrations_entry_is_drawn_with_its_name_and_no_link(): void
    {
        $this->signInHolding([self::VIEW]);
        $renamed = ['record' => ['type' => 'databaseMigration', 'id' => null, 'etag' => '"re8097765d5d025c650b94dba0055f191"', 'name' => '0001_01_01_000000_rename_pages_to_documents', 'parent' => null], 'actor' => ['type' => 'system', 'person' => null, 'integrationKey' => null, 'forPerson' => null, 'cause' => 'migration'], 'operationId' => null];
        $this->api->respond('GET', '/api/v1/auditTransactions', 200, self::entries([[...self::entry(), ...$renamed, 'id' => A::id('renamed'), 'etag' => '"r48858f4a69855632fd5f79e26c75b465"'], self::entry()]));

        $response = $this->get('/admin/audit');

        $response->assertOk()->assertSeeInOrder(['Database migration', '<code data-testid="auditRecordName">0001_01_01_000000_rename_pages_to_documents</code>'], false);
        $response->assertDontSee('recordType=databaseMigration', false);
        $response->assertSee('href="http://localhost/admin/audit?recordType=person&amp;recordId='.A::id('record').'"', false);
    }

    public function test_a_name_the_api_gives_beside_an_id_is_the_links_text_with_the_id_after_it(): void
    {
        $this->signInHolding([self::VIEW]);
        $named = [...self::entry(), 'id' => A::id('named'), 'etag' => '"r713aac221864712ace2cd8a26b21fefa"'];
        $named['actor']['person']['name'] = 'Avery Example';
        $named['record']['name'] = 'Robin Sample';
        $this->api->respond('GET', '/api/v1/auditTransactions', 200, self::entries([$named, self::entry()]));

        $response = $this->get('/admin/audit');

        $response->assertOk()->assertSeeInOrder(['href="http://localhost/admin/audit?actorPersonId='.A::id('actor').'"', '>Avery Example</a>', '<code class="small">'.A::id('actor').'</code>'], false);
        $response->assertSeeInOrder(['href="http://localhost/admin/audit?recordType=person&amp;recordId='.A::id('record').'"', '<span data-testid="auditRecordName">Robin Sample</span></a>', '<code class="small">'.A::id('record').'</code>'], false);
        $this->assertSame(1, substr_count((string) $response->getContent(), 'data-testid="auditRecordName"'), 'A record answered with no name is named by its id alone.');
    }

    public function test_entry_type_and_when_are_on_the_bar_from_the_start_not_set_and_the_rest_under_add_filter(): void
    {
        $this->signInHolding([self::VIEW]);
        $this->api->respond('GET', '/api/v1/auditTransactions', 200, self::entries([]));

        $html = (string) $this->get('/admin/audit')->assertOk()->getContent();

        $this->assertSame([['returnTotalSize' => 'true']], array_column($this->api->callsTo('GET', '/api/v1/auditTransactions'), 'query'), 'Nothing narrows the list that its address does not say.');
        $this->assertSame([['reportKey' => 'auditTrail', 'mine' => 'false', 'limit' => '200']], array_column($this->api->callsTo('GET', '/api/v1/savedViews'), 'query'), 'The page reads the entries and the saved views of their report.');
        $form = self::between($html, '<form method="get" action="http://localhost/admin/audit"', '</form>');
        foreach (['type' => 'Entry type', 'from' => 'When'] as $field => $label) {
            $this->assertMatchesRegularExpression('#data-testid="pill-'.$field.'".*?<summary class="btn mh-btn--soft mh-pill">'.$label.'<#s', $form, $label.' is shown, not set.');
        }
        $this->assertLessThan(strpos($form, 'pill-from'), strpos($form, 'pill-type'));
        foreach (['change' => 'Change', 'signIn' => 'Sign-in', 'security' => 'Security alert'] as $value => $words) {
            $this->assertMatchesRegularExpression('#name="type" value="'.$value.'"\s*>\s*<span>'.$words.'</span>#', $form, 'The types in the words the entries read.');
        }
        $this->assertStringContainsString('<label class="form-label" for="bar-to">Before</label>', $form);
        $more = self::between($form, 'data-testid="addFilter"', '</details>');
        $fields = ['actorPersonId' => 'Done by the person', 'integrationKeyId' => 'Done with the API key', 'personalTokenId' => 'Done with the personal access token', 'aboutPersonId' => 'About', 'recordType' => 'Record type', 'recordId' => 'Record id', 'settingKey' => 'Setting', 'operationId' => 'Action', 'requestId' => 'Request id', 'transactionId' => 'Transaction id'];
        $at = 0;
        foreach ($fields as $field => $label) {
            $here = strpos($more, 'data-testid="more-'.$field.'" data-mh-add="'.$field.'" data-label="'.$label.'"');
            $this->assertNotFalse($here, $label.' is under Add filter.');
            $this->assertGreaterThan($at, $here, 'In the order the list declares.');
            $at = $here;
        }
        foreach (['data-testid="listSearch"', 'data-testid="sort"', 'data-testid="clearAll"', 'data-testid="auditSearch"', 'data-testid="savedViews"', 'own time zone'] as $none) {
            $this->assertStringNotContainsString($none, $html, 'No search, no order, nothing to clear, and nothing of the old filters.');
        }
        $this->assertStringContainsString('<script src="/assets/listBar.js?v=', $html);
    }

    public function test_the_list_opens_on_everything_and_done_by_sends_where_the_work_started(): void
    {
        $this->signInHolding([self::VIEW]);
        $this->api->fallback('GET', '/api/v1/auditTransactions', 200, self::entries([]));

        $opened = (string) $this->get('/admin/audit')->assertOk()->getContent();
        $system = (string) $this->get('/admin/audit?doneBy=system')->assertOk()->getContent();
        $this->get('/admin/audit?doneBy=people')->assertOk();
        $this->get('/admin/audit?doneBy=everything')->assertStatus(303)->assertRedirect('http://localhost/admin/audit');

        $this->assertSame([
            ['returnTotalSize' => 'true'],
            ['actorOrigin' => 'job,import', 'returnTotalSize' => 'true'],
            ['actorOrigin' => 'request,commandLine', 'returnTotalSize' => 'true'],
        ], array_column($this->api->callsTo('GET', '/api/v1/auditTransactions'), 'query'), 'Everything sends no origin.');
        $pill = self::between($opened, 'data-testid="pill-doneBy"', '</details>');
        $this->assertMatchesRegularExpression('#<summary class="btn mh-btn--soft mh-pill">Done by: Everything<#', $pill, 'Shown from the start, on its default.');
        $this->assertMatchesRegularExpression('#name="doneBy" value=""\s+checked\s*>\s*<span>Everything</span>#', $pill, 'The default is chosen, and sends nothing.');
        $this->assertStringNotContainsString('<span>Any</span>', $pill);
        foreach (['people' => 'People and keys', 'system' => 'The system'] as $value => $words) {
            $this->assertMatchesRegularExpression('#name="doneBy" value="'.$value.'"\s*>\s*<span>'.$words.'</span>#', $pill);
        }
        $this->assertStringContainsString('>Done by: The system<', $system);
        $this->assertStringNotContainsString('Show all entries', $opened, 'The list on its default is every entry.');
        $this->assertStringContainsString('<a class="btn btn-outline-primary" href="http://localhost/admin/audit" data-mh-target="listBar listResults">Show all entries</a>', $system, 'Show all entries goes back to everything.');
    }

    public function test_from_shows_the_address_stated_else_the_connections_and_nothing_for_the_systems_work(): void
    {
        $this->signInHolding([self::VIEW]);
        $key = [...self::entry(), 'id' => A::id('keyEntry'), 'etag' => '"r0b7d2c6a1f8e94d3b5a6c7e8f9012345"'];
        $key['from'] = ['statedAddress' => null, 'connectionAddress' => '192.0.2.10', 'vouchedBy' => 'none', 'vouchingIntegrationKeyId' => null];
        $job = [...self::entry(), 'id' => A::id('jobEntry'), 'etag' => '"r1c8e3d7b2a9f05e4c6b7d8e9fa123456"', 'operationId' => null, 'requestId' => null];
        $job['actor'] = ['type' => 'system', 'person' => null, 'integrationKey' => null, 'forPerson' => null, 'cause' => 'queuedJob:lookUpGravatars'];
        $job['from'] = ['statedAddress' => null, 'connectionAddress' => null, 'vouchedBy' => 'none', 'vouchingIntegrationKeyId' => null];
        $this->api->respond('GET', '/api/v1/auditTransactions', 200, self::entries([self::entry(), $key, $job]));

        $html = (string) $this->get('/admin/audit')->assertOk()->getContent();

        preg_match_all('#<td[^>]*data-testid="auditFrom"[^>]*>(.*?)</td>#s', $html, $from);
        $this->assertSame(['198.51.100.7', '192.0.2.10', ''], array_map(trim(...), $from[1]));
        $this->assertStringContainsString('<th scope="col">From</th>', $html);
    }

    public function test_a_filter_added_under_add_filter_is_sent_by_apply_and_drawn_as_its_pill(): void
    {
        $this->signInHolding([self::VIEW]);
        $this->api->respond('GET', '/api/v1/auditTransactions', 200, self::entries([self::entry()], 'nextEntries'));
        $actor = A::id('actor');

        $html = (string) $this->get('/admin/audit?type=change&actorPersonId='.$actor)->assertOk()->getContent();

        $this->assertSame([['actorPersonId' => $actor, 'type' => 'change', 'returnTotalSize' => 'true']], array_column($this->api->callsTo('GET', '/api/v1/auditTransactions'), 'query'));
        $this->assertMatchesRegularExpression('#data-testid="pill-actorPersonId".*?<summary class="btn mh-btn--soft mh-pill mh-pill--set"\s+aria-current="true"\s*>Done by the person: '.$actor.'<#s', $html);
        $this->assertStringContainsString('<a class="btn btn-link btn-sm text-danger mh-bar__remove" href="http://localhost/admin/audit?type=change" data-mh-bar-remove>Remove filter</a>', $html);
        $this->assertStringNotContainsString('data-testid="more-actorPersonId"', $html, 'A filter set is a pill, no longer under Add filter.');
        $this->assertStringContainsString('href="http://localhost/admin/audit?type=change&amp;actorPersonId='.$actor.'&amp;cursor=nextEntries"', $html, 'The next page keeps the filters.');
        $this->assertStringContainsString('href="http://localhost/admin/audit" data-mh-tour-target="barClearAll" data-mh-target="listBar listResults" data-testid="clearAll"', $html);
    }

    public function test_a_link_from_another_page_opens_the_list_with_its_filter_drawn_as_a_pill(): void
    {
        $this->signInHolding([self::VIEW]);
        $this->api->fallback('GET', '/api/v1/auditTransactions', 200, self::entries([]));
        $person = A::id('about');

        $setting = (string) $this->get('/admin/audit?settingKey=backupStaleAfterHours')->assertOk()->getContent();
        $about = (string) $this->get('/admin/audit?aboutPersonId='.$person)->assertOk()->getContent();
        $request = (string) $this->get('/admin/audit?requestId='.A::id('request'))->assertOk()->getContent();

        $this->assertSame([['settingKey' => 'backupStaleAfterHours', 'returnTotalSize' => 'true'], ['aboutPersonId' => $person, 'returnTotalSize' => 'true'], ['requestId' => A::id('request'), 'returnTotalSize' => 'true']], array_column($this->api->callsTo('GET', '/api/v1/auditTransactions'), 'query'));
        $this->assertStringContainsString('>Setting: backupStaleAfterHours<', $setting);
        $this->assertStringContainsString('>About: '.$person.'<', $about);
        $this->assertStringContainsString('>Request id: '.A::id('request').'<', $request);
    }

    public function test_when_is_sent_to_the_list_as_moments_in_the_organizations_zone(): void
    {
        $this->travelTo(new \DateTimeImmutable('2030-01-15T12:00:00Z'));
        $this->signInHolding([self::VIEW, 'reports.report.view', 'reports.reportRun.create', 'reports.reportRun.view'], self::ZONE);
        $this->api->respond('GET', '/api/v1/auditTransactions', 200, self::entries([]));

        $html = (string) $this->get('/admin/audit?from=2030-01-01&to=2030-02-01')->assertOk()->getContent();

        $this->assertSame([['from' => '2030-01-01T05:00:00Z', 'to' => '2030-02-01T05:00:00Z', 'returnTotalSize' => 'true']], array_column($this->api->callsTo('GET', '/api/v1/auditTransactions'), 'query'), 'A day is the moment it begins in the organization\'s time zone.');
        $this->assertStringContainsString('>When: Jan 1 – Jan 31<', $html);
    }

    public function test_a_saved_views_moments_come_back_as_its_days(): void
    {
        $this->signInHolding([self::VIEW], self::ZONE);
        $this->api->fallback('GET', '/api/v1/auditTransactions', 200, self::entries([]));
        $this->api->fallback('GET', '/api/v1/savedViews', 200, A::list([self::savedView(['from' => '2030-01-01T05:00:00Z', 'type' => 'security', 'actorOrigin' => 'request,commandLine'])]));

        $html = (string) $this->get('/admin/audit')->assertOk()->getContent();
        $open = (string) $this->get('/admin/audit?type=security&from=2030-01-01&doneBy=people')->assertOk()->getContent();

        $this->assertStringContainsString('href="http://localhost/admin/audit?type=security&amp;from=2030-01-01&amp;doneBy=people&amp;view='.A::id('mine').'" data-mh-target="listBar listResults">Alerts this year</a>', $html, 'A view of what people and keys did opens on them.');
        $this->assertStringContainsString('<summary class="btn mh-btn--soft">View: Alerts this year<', $open);
    }

    public function test_each_built_in_view_is_a_link_and_the_button_names_the_view_open(): void
    {
        $this->signInHolding([self::VIEW]);
        $this->api->fallback('GET', '/api/v1/auditTransactions', 200, self::entries([]));

        $plain = (string) $this->get('/admin/audit')->assertOk()->getContent();
        $signIns = (string) $this->get('/admin/audit?type=signIn')->assertOk()->getContent();

        $views = self::between($plain, 'data-testid="views"', '</details>');
        $this->assertStringContainsString('<summary class="btn mh-btn--soft">Views<', $views);
        $at = 0;
        foreach (['?type=signIn&amp;view=built-in-sign-ins" data-mh-target="listBar listResults" aria-describedby="listBarBuiltIn">Sign-ins', '?type=security&amp;view=built-in-security-alerts" data-mh-target="listBar listResults" aria-describedby="listBarBuiltIn">Security alerts'] as $view) {
            $here = strpos($views, '<a class="dropdown-item" href="http://localhost/admin/audit'.$view.'<span class="mh-bar__builtIn" title="Built-in view.');
            $this->assertNotFalse($here, $view);
            $this->assertGreaterThan($at, $here);
            $at = $here;
        }
        $this->assertStringContainsString('<summary class="btn mh-btn--soft">View: Sign-ins<', $signIns);
    }

    public function test_an_address_the_reader_mends_is_answered_with_a_redirect_before_anything_is_read(): void
    {
        $this->signInHolding([self::VIEW]);

        $this->get('/admin/audit?from=2030-01-01T08:00&type=everything&requestId=&bogus=1')->assertStatus(303)->assertRedirect('http://localhost/admin/audit');
        $this->get('/admin/audit?savedViewId='.A::id('mine').'&type=change')->assertStatus(303)->assertRedirect('http://localhost/admin/audit?type=change');

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/auditTransactions'), 'The list is asked only at the address as mended.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/savedViews'), 'Nothing is read for the bar of an address to mend.');
    }

    public function test_a_refusal_of_the_list_is_shown_above_the_entries_in_the_apis_words_under_the_bar(): void
    {
        $this->signInHolding([self::VIEW]);
        $this->api->respond('GET', '/api/v1/auditTransactions', 400, A::refusal('invalidArgument', 'Check the search.', ['recordType' => 'This is too long.']));

        $response = $this->get('/admin/audit?recordType=person');

        self::assertAdminPage($response, 400);
        $html = (string) $response->getContent();
        $this->assertLessThan(strpos($html, 'Check the search.'), strpos($html, 'data-testid="listBar"'), 'The bar stays above, to change the filter.');
        $this->assertLessThan(strpos($html, 'Check the search.'), strpos($html, 'data-testid="auditEntries"'));
        $this->assertStringNotContainsString('data-testid="noEntries"', $html);
        $this->assertStringNotContainsString('data-testid="auditTransaction"', $html);
    }

    public function test_a_person_the_api_refuses_sees_its_words_and_the_menu_entry_disabled(): void
    {
        $this->signInHolding(['system.job.view', 'system.scheduledJob.view']);
        $this->api->respond('GET', '/api/v1/auditTransactions', 403, A::refusal('permissionMissing', 'You may not read the audit trail.'));

        $response = $this->get('/admin/audit');

        self::assertAdminPage($response, 403);
        $response->assertSee('You may not read the audit trail.');
        self::assertMenuDisables($response, 'Audit trail');
    }

    public function test_every_control_is_drawn_for_who_may_open_the_list_and_no_export(): void
    {
        $this->signInHolding([self::VIEW]);
        $this->api->respond('GET', '/api/v1/auditTransactions', 200, self::entries([]));

        $html = (string) $this->get('/admin/audit')->assertOk()->getContent();

        $this->assertStringNotContainsString('data-testid="exportForm"', $html, 'The audit trail is not exported from its page.');
        $this->assertMatchesRegularExpression('#<a class="dropdown-item" href="[^"]+" data-mh-modal data-mh-page data-mh-bar-save data-testid="saveAsNewView">Save as new view…</a>#', $html, 'Every person who may open the list keeps views of it.');
        $this->assertControlsDisabledNotLeftOut('/admin/audit', [PermissionKey::SystemAuditEntryView], function (): void {
            $this->api->respond('GET', '/api/v1/auditTransactions', 200, self::entries([self::entry()]));
        });
    }

    public function test_save_view_is_drawn_while_a_view_of_the_persons_own_is_open(): void
    {
        $this->signInHolding([self::VIEW]);
        $this->api->fallback('GET', '/api/v1/auditTransactions', 200, self::entries([]));
        $this->api->fallback('GET', '/api/v1/savedViews', 200, A::list([self::savedView(['type' => 'security'])]));

        $html = (string) $this->get('/admin/audit?type=change&view='.A::id('mine'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<form method="post" action="http://localhost/admin/list-views/'.A::id('mine').'/filters" data-testid="saveView"#', $html, 'Every person who may open the list saves their own view.');
    }

    public function test_the_menu_offers_the_audit_trail_to_a_person_who_may_read_it(): void
    {
        $this->signInHolding([self::VIEW]);
        $this->api->respond('GET', '/api/v1/taskLists', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/metrics', 200, A::list([]));

        self::assertMenuOffers($this->get('/admin')->assertOk(), 'Audit trail');
    }

    public function test_an_empty_trail_says_so_and_a_search_that_finds_nothing_leads_back_to_every_entry(): void
    {
        $this->signInHolding([self::VIEW]);
        $this->api->fallback('GET', '/api/v1/auditTransactions', 200, self::entries([]));

        $this->get('/admin/audit')->assertOk()->assertSee('No entries found.')->assertDontSee('Show all entries');
        $this->get('/admin/audit?type=security')->assertOk()->assertSee('No entries found.')
            ->assertSee('<a class="btn btn-outline-primary" href="http://localhost/admin/audit" data-mh-target="listBar listResults">Show all entries</a>', false);
    }

    public function test_a_value_pressed_in_a_row_filters_the_list_in_place_with_its_pill(): void
    {
        $this->signInHolding([self::VIEW, PermissionKey::ReportsReportView->value, PermissionKey::ReportsReportRunCreate->value, PermissionKey::ReportsReportRunView->value]);
        $this->api->fallback('GET', '/api/v1/auditTransactions', 200, self::entries([self::entry()]));
        $target = ListBar::TARGET;
        $url = 'http://localhost/admin/audit?requestId='.A::id('request');

        $this->get('/admin/audit')->assertOk()->assertSee('<a href="'.e($url).'" data-mh-target="'.$target.'">Everything done in the same step</a>', false);
        $parts = InPlace::parts((string) $this->get($url, InPlace::read($target))->assertOk()->getContent(), $target);

        $this->assertSame(['requestId' => A::id('request'), 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/auditTransactions')[1]['query']);
        $this->assertMatchesRegularExpression('#data-testid="pill-requestId".*?>Request id: '.A::id('request').'<#s', $parts['listBar']);
        $this->assertStringContainsString('Change person name', $parts['listResults']);
    }

    public function test_who_acted_why_and_through_what_are_said_in_words(): void
    {
        $this->signInHolding([self::VIEW]);
        $entry = self::entry();
        $entry['type'] = 'security';
        $entry['actor'] = ['type' => 'system', 'person' => null, 'integrationKey' => null, 'forPerson' => ['id' => A::id('actor'), 'etag' => '"r2449afa67b38b4094e765f4cd493f99b"', 'name' => A::id('actor')], 'cause' => 'queuedJob:deliverWebhook'];
        $entry['credential'] = ['type' => 'link', 'scopes' => ['payLink'], 'personalToken' => null];
        $entry['record'] = ['type' => 'roleGrant', 'id' => A::id('record'), 'etag' => '"racdd92289ff88e98303d46577db84f06"', 'name' => null, 'parent' => null];
        $entry['operationId'] = null;
        $entry['changes'] = [['field' => 'active', 'auditClass' => 'ordinary', 'before' => true, 'after' => false]];
        $this->api->respond('GET', '/api/v1/auditTransactions', 200, self::entries([$entry]));

        $response = $this->get('/admin/audit')->assertOk();

        $response->assertSee('>Security alert</span>', false)->assertSee('The system')->assertSee('For <code>'.A::id('actor').'</code>', false);
        $response->assertSee('By a background job')->assertDontSee('queuedJob');
        $response->assertSee('With an emailed link, limited to a link to pay what is overdue')->assertDontSee('payLink');
        $response->assertSee('Role granted to a person')->assertDontSee('>roleGrant<', false);
        $this->assertSame(['Active Yes → No'], self::changeItems((string) $response->getContent()));
    }

    public function test_a_row_named_through_its_parent_draws_the_parent_first_linked_to_its_entries(): void
    {
        $this->signInHolding([self::VIEW]);
        $entry = self::entry();
        $entry['record'] = ['type' => 'contactPoint', 'id' => A::id('record'), 'etag' => '"racdd92289ff88e98303d46577db84f06"', 'name' => null, 'parent' => ['type' => 'person', 'id' => A::id('parent'), 'etag' => '"r2449afa67b38b4094e765f4cd493f99b"', 'name' => 'Robin Sample']];
        $this->api->respond('GET', '/api/v1/auditTransactions', 200, self::entries([$entry]));

        $response = $this->get('/admin/audit')->assertOk();

        $parent = self::between((string) $response->getContent(), 'data-testid="auditRecordParent"', '</a>');
        $this->assertStringContainsString('Robin Sample', $parent);
        $response->assertSee('recordType=person&amp;recordId='.A::id('parent').'"', false);
        $response->assertSeeInOrder(['Person', 'Robin Sample', '›', 'Contact detail']);
    }

    public function test_an_entry_made_with_a_personal_token_names_the_token_which_lists_its_entries_as_a_filter(): void
    {
        $this->signInHolding([self::VIEW]);
        $entry = self::entry();
        $entry['credential'] = ['type' => 'personalToken', 'scopes' => ['everything'], 'personalToken' => ['id' => A::id('token'), 'etag' => '"rff378bfccf9af4cca5e8e405a184caa9"', 'name' => 'Calendar script']];
        $this->api->respond('GET', '/api/v1/auditTransactions', 200, self::entries([$entry]));

        $html = (string) $this->get('/admin/audit')->assertOk()->getContent();

        $this->assertStringContainsString('<span data-testid="auditPersonalToken">with the token <a href="http://localhost/admin/audit?personalTokenId='.A::id('token').'" data-mh-target="listBar listResults">Calendar script</a></span>', $html);
        $this->assertStringNotContainsString('With a personal access token', $html, 'The token\'s name says it once.');

        $this->api->respond('GET', '/api/v1/auditTransactions', 200, self::entries([$entry]));
        $filtered = (string) $this->get('/admin/audit?personalTokenId='.A::id('token'))->assertOk()->getContent();

        $this->assertSame(['personalTokenId' => A::id('token'), 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/auditTransactions')[1]['query']);
        $this->assertMatchesRegularExpression('#data-testid="pill-personalTokenId".*?<summary class="btn mh-btn--soft mh-pill mh-pill--set"\s+aria-current="true"\s*>Done with the personal access token: '.A::id('token').'<#s', $filtered);
        $this->assertStringContainsString('<a class="btn btn-link btn-sm text-danger mh-bar__remove" href="http://localhost/admin/audit" data-mh-bar-remove>Remove filter</a>', $filtered);
    }

    public function test_an_entry_made_with_a_personal_token_says_what_the_token_could_do(): void
    {
        $this->signInHolding([self::VIEW]);
        $whole = self::entry();
        $whole['credential'] = ['type' => 'personalToken', 'scopes' => ['everything'], 'personalToken' => ['id' => A::id('token'), 'etag' => '"rff378bfccf9af4cca5e8e405a184caa9"', 'name' => 'Calendar script']];
        $limited = self::entry();
        $limited['id'] = A::id('limitedEntry');
        $limited['credential'] = ['type' => 'personalToken', 'scopes' => ['moneyRead', 'eventsChange', 'rolePowers'], 'personalToken' => ['id' => A::id('doorToken'), 'etag' => '"rfe8fe32499553e53c7ccbf92d9010e4a"', 'name' => 'Door script']];
        $this->api->respond('GET', '/api/v1/auditTransactions', 200, self::entries([$whole, $limited]));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/personalTokenScopes', 200, A::personalTokenScopes());

        $response = $this->get('/admin/audit')->assertOk();

        $response->assertSeeInOrder([
            'Calendar script', 'data-testid="auditCredential">Everything they can do</div>',
            'Door script', 'data-testid="auditCredential">Money: read. Events: read and change, with their admin work.</div>',
        ], false);
        $response->assertDontSee('Limited to money read');
    }

    public function test_a_row_of_several_entries_shows_the_first_record_and_opens_on_each_entry_in_order(): void
    {
        $this->signInHolding([self::VIEW]);
        $holding = [...self::entry(), 'id' => A::id('holdingEntry'), 'operationId' => 'grantCertification', 'record' => ['type' => 'certificationHolding', 'id' => A::id('holding'), 'etag' => '"r6f1d2c3b4a5968778695a4b3c2d1e0f9"', 'name' => 'Sample certification', 'parent' => null]];
        $holding['changes'] = [['field' => 'revokedAt', 'auditClass' => 'ordinary', 'before' => null, 'after' => null]];
        $grant = [...self::entry(), 'id' => A::id('grantEntry'), 'etag' => '"r2ecf1c4f89931b713f8bf275497fc9e0"', 'operationId' => 'grantCertification', 'record' => ['type' => 'certificationGrant', 'id' => A::id('grant'), 'etag' => '"r0a1b2c3d4e5f60718293a4b5c6d7e8f9"', 'name' => null, 'parent' => null]];
        $grant['changes'] = [['field' => 'certificationHoldingId', 'auditClass' => 'ordinary', 'before' => null, 'after' => A::id('holding')], ['field' => 'method', 'auditClass' => 'ordinary', 'before' => null, 'after' => 'byHand'], ['field' => 'renewsHoldingId', 'auditClass' => 'ordinary', 'before' => A::id('holding'), 'after' => null]];
        $gained = self::transaction($holding, $grant);
        $this->api->respond('GET', '/api/v1/auditTransactions', 200, self::page([$gained]));

        $html = (string) $this->get('/admin/audit')->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'data-testid="auditTransaction"'), 'One act is one row.');
        $this->assertStringContainsString('<a href="http://localhost/admin/audit?transactionId='.$gained['id'].'" data-mh-target="listBar listResults" data-testid="auditTransactionLink">', $html, 'Its time lists that one transaction.');
        $what = self::between($html, '>Grant certification</a>', '</td>');
        $this->assertStringContainsString('Sample certification', $what);
        $this->assertStringContainsString('<span data-testid="auditMoreRecords">and 1 more record</span>', $what);
        $this->assertSame(['2 records, 3 changes'], self::summaries($html));
        $opened = self::between($html, 'data-testid="auditChanges"', '</details>');
        $this->assertSame(2, substr_count($opened, 'data-testid="auditTransactionEntry"'));
        $this->assertLessThan(strpos($opened, 'Grant of a certification'), strpos($opened, 'Certification held'), 'The entries in order, the holding first.');
        $this->assertSame(['Revoked at — → —', 'Method — → byHand', 'Renews holding id '.A::id('holding').' → —'], self::changeItems($html), 'The grant\'s field set to the holding above it is left out; a reference cleared stays.');
    }

    public function test_a_row_longer_than_a_page_says_how_many_it_shows_and_links_to_the_transaction(): void
    {
        $this->signInHolding([self::VIEW]);
        $second = [...self::entry(), 'id' => A::id('second'), 'etag' => '"r4a8209523fd77a4955275e3275ff93f4"', 'record' => ['type' => 'person', 'id' => A::id('other'), 'etag' => '"r0a1b2c3d4e5f60718293a4b5c6d7e8f9"', 'name' => null, 'parent' => null]];
        $long = ['etag' => '"r6f77c43a3d708770472beaea090aad14"', ...self::transaction(self::entry(), $second), 'entryCount' => 120, 'entriesTruncated' => true];
        $this->api->respond('GET', '/api/v1/auditTransactions', 200, self::page([$long]));

        $html = (string) $this->get('/admin/audit')->assertOk()->getContent();

        $this->assertStringContainsString('<div class="small mt-1" data-testid="auditTruncated">Showing the first 2 of 120 records. <a href="http://localhost/admin/audit?transactionId='.$long['id'].'" data-mh-target="listBar listResults">See this transaction</a></div>', $html);
        $this->assertStringContainsString('and 119 more records', $html);
    }

    public function test_one_transaction_lists_its_entries_one_by_one_a_page_at_a_time_under_its_header_and_the_bars_filters(): void
    {
        $this->signInHolding([self::VIEW]);
        $stamp = 'tx'.A::id('entry').'0000';
        $first = ['etag' => '"r82d00918bb43039cc7b5787e6730cf99"', ...self::entry(), 'transactionId' => $stamp];
        $later = [...self::entry(), 'id' => A::id('later'), 'etag' => '"r0cd10d1425f7c10036ebd288defbf73b"', 'at' => '2030-03-04T05:06:07Z', 'transactionId' => $stamp, 'record' => ['type' => 'person', 'id' => A::id('other'), 'etag' => '"r0a1b2c3d4e5f60718293a4b5c6d7e8f9"', 'name' => null, 'parent' => null]];
        $header = [...self::transaction($first, $later), 'id' => $stamp, 'etag' => '"rea2d5727fbca70e689949ba028657491"', 'at' => '2030-01-02T03:04:05Z'];
        $this->api->fallback('GET', '/api/v1/auditTransactions', 200, self::page([$header]));
        $this->api->respond('GET', '/api/v1/auditEntries', 200, [...A::list([$first], 'secondPage'), 'recordsNotFollowed' => 0]);
        $this->api->respond('GET', '/api/v1/auditEntries', 200, [...A::list([$later]), 'recordsNotFollowed' => 0]);

        $opened = (string) $this->get('/admin/audit?type=change&transactionId='.$stamp)->assertOk()->getContent();
        $next = (string) $this->get('/admin/audit?type=change&transactionId='.$stamp.'&cursor=secondPage')->assertOk()->getContent();

        $this->assertSame([['type' => 'change', 'transactionId' => $stamp, 'returnTotalSize' => 'true'], ['type' => 'change', 'transactionId' => $stamp, 'cursor' => 'secondPage', 'returnTotalSize' => 'true']], array_column($this->api->callsTo('GET', '/api/v1/auditEntries'), 'query'), 'The bar\'s other filters apply within the transaction.');
        $this->assertSame([['transactionId' => $stamp, 'limit' => '1'], ['transactionId' => $stamp, 'limit' => '1']], array_column($this->api->callsTo('GET', '/api/v1/auditTransactions'), 'query'), 'The header is read from the transaction.');
        $this->assertStringContainsString('href="http://localhost/admin/audit?type=change&amp;transactionId='.$stamp.'&amp;cursor=secondPage"', $opened);
        $this->assertStringContainsString('data-testid="auditTransactionEntry" data-id="'.A::id('later').'"', $next, 'The entries past the first page are read.');
        $this->assertSame(1, substr_count($next, 'data-testid="auditTransactionHeader"'), 'Who and the action are drawn once above the entries.');
        $this->assertSame(self::between($opened, 'data-testid="auditTransactionHeader"', '</div>'), self::between($next, 'data-testid="auditTransactionHeader"', '</div>'), 'The header does not move between pages.');
        $this->assertMatchesRegularExpression('#data-testid="pill-transactionId".*?>Transaction id: '.$stamp.'<#s', $opened, 'The bar is drawn, the transaction a pill.');
        $this->assertMatchesRegularExpression('#data-testid="pill-type".*?>Entry type: Change<#s', $opened);
    }

    public function test_a_records_history_lists_the_transactions_that_hold_it(): void
    {
        $this->signInHolding([self::VIEW]);
        $this->api->respond('GET', '/api/v1/auditTransactions', 200, self::entries([self::entry()]));
        $this->api->respond('GET', '/api/v1/auditTransactions', 200, self::entries([self::entry()]));

        $this->get('/admin/audit')->assertOk()->assertSee('href="http://localhost/admin/audit?recordType=person&amp;recordId='.A::id('record').'"', false);
        $history = (string) $this->get('/admin/audit?recordType=person&recordId='.A::id('record'))->assertOk()->getContent();

        $this->assertSame(['recordType' => 'person', 'recordId' => A::id('record'), 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/auditTransactions')[1]['query']);
        $this->assertStringContainsString('data-testid="auditTransaction" data-id="'.self::transaction(self::entry())['id'].'"', $history);
    }

    /**
     * A page of transactions as the API answers it, each of one entry.
     *
     * @param  list<array<string, mixed>>  $items  The entries.
     * @param  ?string  $nextCursor  The next page's cursor; null for none.
     * @return array<string, mixed>
     */
    private static function entries(array $items, ?string $nextCursor = null): array
    {
        return self::page(array_map(static fn (array $entry): array => self::transaction($entry), $items), $nextCursor);
    }

    /**
     * A page of transactions as the API answers it.
     *
     * @param  list<array<string, mixed>>  $transactions  The transactions.
     * @param  ?string  $nextCursor  The next page's cursor; null for none.
     * @return array<string, mixed>
     */
    private static function page(array $transactions, ?string $nextCursor = null): array
    {
        return [...A::list($transactions, $nextCursor), 'recordsNotFollowed' => 0];
    }

    /**
     * A transaction as the API answers it: its entries, each carrying its id, and who, how, from where and
     * the first record, as its first entry has them.
     *
     * @param  array<string, mixed>  ...$entries  Its entries, oldest first; the first names the transaction by its own id.
     * @return array<string, mixed>
     */
    private static function transaction(array ...$entries): array
    {
        $first = $entries[0];
        $id = 'tx'.$first['id'].'0000';
        $entries = array_map(static fn (array $entry): array => [...$entry, 'transactionId' => $id], array_values($entries));

        return [
            'id' => $id,
            'etag' => '"r'.md5($id).'"',
            'at' => $first['at'],
            'actor' => $first['actor'],
            'credential' => $first['credential'],
            'operationId' => $first['operationId'],
            'from' => $first['from'],
            'requestId' => $first['requestId'],
            'record' => $first['record'],
            'entries' => $entries,
            'entryCount' => count($entries),
            'entriesTruncated' => false,
        ];
    }

    /**
     * An entry as the API answers it: a change of a person's name, and of a secret field.
     *
     * @return array<string, mixed>
     */
    private static function entry(): array
    {
        return [
            'id' => A::id('entry'),
            'etag' => '"rf801bc7fc96aed3d37fcd81ee0c26b10"',
            'at' => A::MOMENT,
            'type' => 'change',
            'actor' => ['type' => 'person', 'person' => ['id' => A::id('actor'), 'etag' => '"r2449afa67b38b4094e765f4cd493f99b"', 'name' => A::id('actor')], 'integrationKey' => null, 'forPerson' => null, 'cause' => null],
            'credential' => ['type' => 'token', 'scopes' => ['everything'], 'personalToken' => null],
            'operationId' => 'changePersonName',
            'record' => ['type' => 'person', 'id' => A::id('record'), 'etag' => '"racdd92289ff88e98303d46577db84f06"', 'name' => null, 'parent' => null],
            'changes' => [
                ['field' => 'name', 'auditClass' => 'ordinary', 'before' => 'Old Name', 'after' => 'New Name'],
                ['field' => 'secondFactor', 'auditClass' => 'secret', 'before' => null, 'after' => null],
                ['field' => 'dateOfBirth', 'auditClass' => 'sensitive', 'before' => '1990-01-02', 'after' => '1990-02-01'],
                ['field' => 'phone', 'auditClass' => 'sensitive', 'before' => null, 'after' => null],
            ],
            'from' => ['statedAddress' => '198.51.100.7', 'connectionAddress' => '192.0.2.10', 'vouchedBy' => 'frontendKey', 'vouchingIntegrationKeyId' => A::id('key')],
            'requestId' => A::id('request'),
            'transactionId' => null,
        ];
    }

    /**
     * A saved view of the audit trail's report, the caller's own.
     *
     * @param  array<string, string>  $parameters  Its parameters, as the report takes them.
     * @return array<string, mixed>
     */
    private static function savedView(array $parameters): array
    {
        return [
            'id' => A::id('mine'),
            'etag' => '"rf009665e68fd21b4f056b917b8be49d6"', 'reportKey' => 'auditTrail', 'name' => 'Alerts this year', 'groupBy' => null, 'parameters' => $parameters,
            'sort' => null, 'shared' => true, 'madeBy' => null, 'yours' => ['mayChange' => true, 'mayRemove' => true], 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT,
        ];
    }

    /**
     * The words of each fold's summary of changes that a page draws.
     *
     * @param  string  $html  The page.
     * @return list<string>
     */
    private static function summaries(string $html): array
    {
        preg_match_all('#<details data-testid="auditChanges">\s*<summary[^>]*>(.*?)</summary>#s', $html, $found);

        return array_map(static fn (string $item): string => trim(html_entity_decode(strip_tags($item))), $found[1]);
    }

    /**
     * The text of each change a page draws, its spaces closed up.
     *
     * @param  string  $html  The page.
     * @return list<string>
     */
    private static function changeItems(string $html): array
    {
        preg_match_all('#<li data-testid="auditChange">(.*?)</li>#s', $html, $found);

        return array_map(static fn (string $item): string => trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($item)))), $found[1]);
    }

    /**
     * The part of a page from one text to the next text after it.
     *
     * @param  string  $html  The page.
     * @param  string  $from  Where the part begins.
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
