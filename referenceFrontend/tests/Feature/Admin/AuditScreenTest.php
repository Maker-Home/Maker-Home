<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Audit\AuditList;
use App\Support\Admin\Lists\ListBar;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Kit\NoPermission;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The audit trail's screen (docs/design.md AUD-7, AUD-2, ADM-1) through the whole frontend, the API
 * answering as the contract describes listAuditEntries: the list drawn from what it declares, under the
 * list's bar, with Entry type and When shown from the start and the other filters under Add filter, each
 * day sent as the moment it begins, a link that sets a filter drawing its pill, the built-in views, a
 * mended address, Export in the header, a refusal above the entries, and each entry with who did it,
 * through what, from where and each change as its class allows.
 */
final class AuditScreenTest extends AdminScreenTestCase
{
    /** The permission that opens the audit trail. */
    private const string VIEW = 'system.audit.view';

    /** The organization's time zone in the tests of days, so a day and the moment it begins differ. */
    private const string ZONE = 'America/New_York';

    public function test_the_audit_screen_registers_its_lists_declaration(): void
    {
        $this->assertEquals(AuditList::declaration(), app(ListRegistry::class)->named(AuditList::ROUTE));
    }

    public function test_each_entry_shows_who_through_what_from_where_and_each_change_as_its_class_allows(): void
    {
        $this->signInHolding([self::VIEW]);
        $this->api->answer('GET', '/api/v1/auditEntries', 200, self::entries([self::entry()], 'nextEntries'));

        $response = $this->get('/admin/audit');

        self::assertAdminPage($response);
        $person = A::id('actor');
        $record = A::id('record');
        $response->assertSee('>Change</span>', false)->assertSee('<code>'.$person.'</code>', false);
        $response->assertSee('<div class="small text-secondary" data-testid="auditCredential">Signed in</div>', false)->assertDontSee('everything');
        $response->assertSee('href="http://localhost/admin/audit?operationId=changePersonName" data-mh-target="listBar listResults listExport">Change person name</a>', false)->assertDontSee('>changePersonName<', false);
        $response->assertSeeInOrder(['Change person name', 'Person', '<code>'.$record.'</code>'], false);
        $this->assertSame([
            'Name Old Name → New Name',
            'Second factor changed (a secret, never recorded)',
            'Date of birth 1990-01-02 → 1990-02-01 (sensitive)',
            'Phone changed (the values were removed, or you do not have permission to see them)',
        ], self::changeItems((string) $response->getContent()), 'Each change is drawn as its audit class allows, and a sensitive one with its values gone does not read as empty to empty.');
        $this->assertSame(['4 changes'], self::summaries((string) $response->getContent()), 'The changes are folded under the entry, and the fold says how many it holds.');
        $response->assertSee('<td data-label="IP address">198.51.100.7</td>', false);
        $response->assertDontSee('192.0.2.10')->assertDontSee('frontendKey');
        $response->assertSeeInOrder(['<details data-testid="auditChanges">', '<a href="http://localhost/admin/audit?requestId='.A::id('request').'" data-mh-target="listBar listResults listExport">Everything done in the same step</a>', '</details>'], false);
        $response->assertSee('href="http://localhost/admin/audit?actorPersonId='.$person.'"', false);
        $response->assertSee('href="http://localhost/admin/audit?recordType=person&amp;recordId='.$record.'"', false);
        $response->assertSee('href="http://localhost/admin/audit?cursor=nextEntries"', false);
    }

    public function test_a_database_migrations_entry_is_drawn_with_its_name_and_no_link(): void
    {
        $this->signInHolding([self::VIEW]);
        $renamed = ['record' => ['type' => 'databaseMigration', 'id' => null, 'etag' => '"re8097765d5d025c650b94dba0055f191"', 'name' => '0001_01_01_000000_rename_pages_to_documents'], 'actor' => ['type' => 'system', 'personId' => null, 'integrationKeyId' => null, 'forPersonId' => null, 'cause' => 'migration'], 'operationId' => null];
        $this->api->answer('GET', '/api/v1/auditEntries', 200, self::entries([[...self::entry(), ...$renamed, 'id' => A::id('renamed'), 'etag' => '"r48858f4a69855632fd5f79e26c75b465"'], self::entry()]));

        $response = $this->get('/admin/audit');

        $response->assertOk()->assertSeeInOrder(['Database migration', '<code data-testid="auditRecordName">0001_01_01_000000_rename_pages_to_documents</code>'], false);
        $response->assertDontSee('recordType=databaseMigration', false);
        $response->assertSee('href="http://localhost/admin/audit?recordType=person&amp;recordId='.A::id('record').'"', false);
    }

    public function test_a_records_name_given_beside_its_id_is_drawn_after_the_ids_link_as_plain_text(): void
    {
        $this->signInHolding([self::VIEW]);
        $revoked = ['record' => ['type' => 'signInSession', 'id' => A::id('token'), 'etag' => '"rff378bfccf9af4cca5e8e405a184caa9"', 'name' => 'Calendar script'], 'operationId' => 'revokePersonalToken'];
        $this->api->answer('GET', '/api/v1/auditEntries', 200, self::entries([[...self::entry(), ...$revoked, 'id' => A::id('revoked'), 'etag' => '"r713aac221864712ace2cd8a26b21fefa"'], self::entry()]));

        $response = $this->get('/admin/audit');

        $response->assertOk()->assertSeeInOrder(['href="http://localhost/admin/audit?recordType=signInSession&amp;recordId='.A::id('token').'"', '<code>'.A::id('token').'</code></a>', '<span data-testid="auditRecordName">Calendar script</span>'], false);
        $this->assertSame(1, substr_count((string) $response->getContent(), 'data-testid="auditRecordName"'), 'A record answered with no name draws none.');
    }

    public function test_entry_type_and_when_are_on_the_bar_from_the_start_not_set_and_the_rest_under_add_filter(): void
    {
        $this->signInHolding([self::VIEW]);
        $this->api->answer('GET', '/api/v1/auditEntries', 200, self::entries([]));

        $html = (string) $this->get('/admin/audit')->assertOk()->getContent();

        $this->assertSame([[]], array_column($this->api->callsTo('GET', '/api/v1/auditEntries'), 'query'), 'Nothing narrows the list that its address does not say.');
        $this->assertSame([['reportKey' => 'auditTrail', 'mine' => 'false', 'limit' => '200']], array_column($this->api->callsTo('GET', '/api/v1/savedViews'), 'query'), 'The page reads the entries and the saved views of their report.');
        $form = self::between($html, '<form method="get" action="http://localhost/admin/audit"', '</form>');
        foreach (['type' => 'Entry type', 'from' => 'When'] as $field => $label) {
            $this->assertMatchesRegularExpression('#data-testid="pill-'.$field.'".*?<summary class="mh-pill" >'.$label.'<#s', $form, $label.' is shown, not set.');
        }
        $this->assertLessThan(strpos($form, 'pill-from'), strpos($form, 'pill-type'));
        foreach (['change' => 'Change', 'sensitiveRead' => 'Sensitive details viewed', 'signIn' => 'Sign-in', 'security' => 'Security alert'] as $value => $words) {
            $this->assertMatchesRegularExpression('#name="type" value="'.$value.'"\s*>\s*<span>'.$words.'</span>#', $form, 'The types in the words the entries read.');
        }
        $this->assertStringContainsString('<label class="form-label" for="bar-to">Before</label>', $form);
        $more = self::between($form, 'data-testid="addFilter"', '</details>');
        $fields = ['actorPersonId' => 'Done by', 'integrationKeyId' => 'Done with the API key', 'personalTokenId' => 'Done with the personal access token', 'aboutPersonId' => 'About', 'recordType' => 'Record type', 'recordId' => 'Record id', 'settingKey' => 'Setting', 'operationId' => 'Action', 'requestId' => 'Request id'];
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

    public function test_a_filter_added_under_add_filter_is_sent_by_apply_and_drawn_as_its_pill(): void
    {
        $this->signInHolding([self::VIEW]);
        $this->api->answer('GET', '/api/v1/auditEntries', 200, self::entries([self::entry()], 'nextEntries'));
        $actor = A::id('actor');

        $html = (string) $this->get('/admin/audit?type=change&actorPersonId='.$actor)->assertOk()->getContent();

        $this->assertSame([['actorPersonId' => $actor, 'type' => 'change']], array_column($this->api->callsTo('GET', '/api/v1/auditEntries'), 'query'));
        $this->assertMatchesRegularExpression('#data-testid="pill-actorPersonId".*?<summary class="mh-pill mh-pill--set"\s+aria-current="true"\s*>Done by: '.$actor.'<#s', $html);
        $this->assertStringContainsString('<a class="btn btn-link btn-sm text-danger mh-bar__remove" href="http://localhost/admin/audit?type=change" data-mh-bar-remove>Remove filter</a>', $html);
        $this->assertStringNotContainsString('data-testid="more-actorPersonId"', $html, 'A filter set is a pill, no longer under Add filter.');
        $this->assertStringContainsString('href="http://localhost/admin/audit?type=change&amp;actorPersonId='.$actor.'&amp;cursor=nextEntries"', $html, 'The next page keeps the filters.');
        $this->assertStringContainsString('href="http://localhost/admin/audit" data-testid="clearAll"', $html);
    }

    public function test_a_link_from_another_page_opens_the_list_with_its_filter_drawn_as_a_pill(): void
    {
        $this->signInHolding([self::VIEW]);
        $this->api->fallback('GET', '/api/v1/auditEntries', 200, self::entries([]));
        $person = A::id('about');

        $setting = (string) $this->get('/admin/audit?settingKey=backupStaleAfterHours')->assertOk()->getContent();
        $about = (string) $this->get('/admin/audit?aboutPersonId='.$person)->assertOk()->getContent();
        $request = (string) $this->get('/admin/audit?requestId='.A::id('request'))->assertOk()->getContent();

        $this->assertSame([['settingKey' => 'backupStaleAfterHours'], ['aboutPersonId' => $person], ['requestId' => A::id('request')]], array_column($this->api->callsTo('GET', '/api/v1/auditEntries'), 'query'));
        $this->assertStringContainsString('>Setting: backupStaleAfterHours<', $setting);
        $this->assertStringContainsString('>About: '.$person.'<', $about);
        $this->assertStringContainsString('>Request id: '.A::id('request').'<', $request);
    }

    public function test_when_is_sent_to_the_list_and_to_the_report_as_moments_in_the_organizations_zone(): void
    {
        $this->travelTo(new \DateTimeImmutable('2030-01-15T12:00:00Z'));
        $this->signInHolding([self::VIEW, 'reports.report.run'], self::ZONE);
        $this->api->answer('GET', '/api/v1/auditEntries', 200, self::entries([]));

        $html = (string) $this->get('/admin/audit?from=2030-01-01&to=2030-02-01')->assertOk()->getContent();

        $this->assertSame([['from' => '2030-01-01T05:00:00Z', 'to' => '2030-02-01T05:00:00Z']], array_column($this->api->callsTo('GET', '/api/v1/auditEntries'), 'query'), 'A day is the moment it begins in the organization\'s time zone.');
        $this->assertStringContainsString('>When: Jan 1 – Jan 31<', $html);
        $export = self::between($html, '<form method="post" action="http://localhost/admin/reports/auditTrail/export"', '</form>');
        $this->assertStringContainsString('<input type="hidden" name="parameters[from]" value="2030-01-01T05:00:00Z">', $export);
        $this->assertStringContainsString('<input type="hidden" name="parameters[to]" value="2030-02-01T05:00:00Z">', $export);
    }

    public function test_a_saved_views_moments_come_back_as_its_days(): void
    {
        $this->signInHolding([self::VIEW], self::ZONE);
        $this->api->fallback('GET', '/api/v1/auditEntries', 200, self::entries([]));
        $this->api->fallback('GET', '/api/v1/savedViews', 200, A::list([self::savedView(['from' => '2030-01-01T05:00:00Z', 'type' => 'security'])]));

        $html = (string) $this->get('/admin/audit')->assertOk()->getContent();
        $open = (string) $this->get('/admin/audit?type=security&from=2030-01-01')->assertOk()->getContent();

        $this->assertStringContainsString('href="http://localhost/admin/audit?type=security&amp;from=2030-01-01&amp;view='.A::id('mine').'" data-mh-target="listBar listResults listExport" >Alerts this year</a>', $html);
        $this->assertStringContainsString('<summary class="btn btn-outline-secondary">View: Alerts this year<', $open);
    }

    public function test_each_built_in_view_is_a_link_and_the_button_names_the_view_open(): void
    {
        $this->signInHolding([self::VIEW]);
        $this->api->fallback('GET', '/api/v1/auditEntries', 200, self::entries([]));

        $plain = (string) $this->get('/admin/audit')->assertOk()->getContent();
        $signIns = (string) $this->get('/admin/audit?type=signIn')->assertOk()->getContent();

        $views = self::between($plain, 'data-testid="views"', '</details>');
        $this->assertStringContainsString('<summary class="btn btn-outline-secondary">Views<', $views);
        $at = 0;
        foreach (['?type=signIn&amp;view=built-in-sign-ins" data-mh-target="listBar listResults listExport" aria-describedby="listBarBuiltIn" >Sign-ins', '?type=security&amp;view=built-in-security-alerts" data-mh-target="listBar listResults listExport" aria-describedby="listBarBuiltIn" >Security alerts', '?type=sensitiveRead&amp;view=built-in-sensitive-details-viewed" data-mh-target="listBar listResults listExport" aria-describedby="listBarBuiltIn" >Sensitive details viewed'] as $view) {
            $here = strpos($views, '<a class="mh-bar__choice" href="http://localhost/admin/audit'.$view.'<span class="mh-bar__builtIn" title="Built-in view.');
            $this->assertNotFalse($here, $view);
            $this->assertGreaterThan($at, $here);
            $at = $here;
        }
        $this->assertStringContainsString('<summary class="btn btn-outline-secondary">View: Sign-ins<', $signIns);
    }

    public function test_an_address_the_reader_mends_is_answered_with_a_redirect_before_anything_is_read(): void
    {
        $this->signInHolding([self::VIEW]);

        $this->get('/admin/audit?from=2030-01-01T08:00&type=everything&requestId=&bogus=1')->assertStatus(303)->assertRedirect('http://localhost/admin/audit');
        $this->get('/admin/audit?savedViewId='.A::id('mine').'&type=change')->assertStatus(303)->assertRedirect('http://localhost/admin/audit?type=change');

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/auditEntries'), 'The list is asked only at the address as mended.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/savedViews'), 'Nothing is read for the bar of an address to mend.');
    }

    public function test_export_in_the_header_runs_the_report_with_the_lists_filters(): void
    {
        $this->signInHolding([self::VIEW, 'reports.report.run']);
        $this->api->answer('GET', '/api/v1/auditEntries', 200, self::entries([]));

        $html = (string) $this->get('/admin/audit?type=sensitiveRead&actorPersonId='.A::id('actor'))->assertOk()->getContent();

        $export = self::between($html, '<form method="post" action="http://localhost/admin/reports/auditTrail/export"', '</form>');
        $this->assertLessThan(strpos($html, 'data-testid="listBar"'), strpos($html, 'reports/auditTrail/export'), 'Export is in the page\'s header, over the bar.');
        $this->assertStringContainsString('<input type="hidden" name="parameters[type]" value="sensitiveRead">', $export);
        $this->assertStringContainsString('<input type="hidden" name="parameters[actorPersonId]" value="'.A::id('actor').'">', $export);
        $this->assertStringContainsString('<input type="hidden" name="list" value="/admin/audit">', $export);
    }

    public function test_a_refusal_of_the_list_is_shown_above_the_entries_in_the_apis_words_under_the_bar(): void
    {
        $this->signInHolding([self::VIEW]);
        $this->api->answer('GET', '/api/v1/auditEntries', 400, A::refusal('malformed', 'Check the search.', ['recordType' => 'This is too long.']));

        $response = $this->get('/admin/audit?recordType=person');

        self::assertAdminPage($response, 400);
        $html = (string) $response->getContent();
        $this->assertLessThan(strpos($html, 'Check the search.'), strpos($html, 'data-testid="listBar"'), 'The bar stays above, to change the filter.');
        $this->assertLessThan(strpos($html, 'Check the search.'), strpos($html, 'data-testid="auditEntries"'));
        $this->assertStringNotContainsString('data-testid="noEntries"', $html);
        $this->assertStringNotContainsString('data-testid="auditEntry"', $html);
    }

    public function test_a_person_the_api_refuses_sees_its_words_and_the_menu_entry_disabled(): void
    {
        $this->signInHolding(['system.job.view']);
        $this->api->answer('GET', '/api/v1/auditEntries', 403, A::refusal('permissionMissing', 'You may not read the audit trail.'));

        $response = $this->get('/admin/audit');

        self::assertAdminPage($response, 403);
        $response->assertSee('You may not read the audit trail.');
        self::assertMenuDisables($response, 'Audit trail');
    }

    public function test_export_is_drawn_disabled_without_its_permission_and_every_control_is_drawn_for_who_may_open_the_list(): void
    {
        $this->signInHolding([self::VIEW]);
        $this->api->answer('GET', '/api/v1/auditEntries', 200, self::entries([]));

        $html = (string) $this->get('/admin/audit')->assertOk()->getContent();

        $this->assertStringContainsString('disabled title="'.NoPermission::WORDS.'" data-testid="exportForm">Export', $html);
        $this->assertStringNotContainsString('action="http://localhost/admin/reports/auditTrail/export"', $html);
        $this->assertMatchesRegularExpression('#<a class="mh-bar__choice" href="[^"]+" data-mh-modal data-mh-page data-mh-bar-save data-testid="saveAsNewView">Save as new view…</a>#', $html, 'Every person who may open the list keeps views of it.');
        $this->assertControlsDisabledNotLeftOut('/admin/audit', [PermissionKey::SystemAuditView], function (): void {
            $this->api->answer('GET', '/api/v1/auditEntries', 200, self::entries([self::entry()]));
        });
    }

    public function test_save_view_is_drawn_while_a_view_of_the_persons_own_is_open(): void
    {
        $this->signInHolding([self::VIEW]);
        $this->api->fallback('GET', '/api/v1/auditEntries', 200, self::entries([]));
        $this->api->fallback('GET', '/api/v1/savedViews', 200, A::list([self::savedView(['type' => 'security'])]));

        $html = (string) $this->get('/admin/audit?type=change&view='.A::id('mine'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<form method="post" action="http://localhost/admin/listViews/'.A::id('mine').'/filters" data-testid="saveView"#', $html, 'Every person who may open the list saves their own view.');
    }

    public function test_the_menu_offers_the_audit_trail_to_a_person_who_may_read_it(): void
    {
        $this->signInHolding([self::VIEW]);
        $this->api->answer('GET', '/api/v1/queues', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/metrics', 200, A::list([]));

        self::assertMenuOffers($this->get('/admin')->assertOk(), 'Audit trail');
    }

    public function test_an_empty_trail_says_so_and_a_search_that_finds_nothing_leads_back_to_every_entry(): void
    {
        $this->signInHolding([self::VIEW]);
        $this->api->fallback('GET', '/api/v1/auditEntries', 200, self::entries([]));

        $this->get('/admin/audit')->assertOk()->assertSee('No entries found.')->assertDontSee('Show all entries');
        $this->get('/admin/audit?type=security')->assertOk()->assertSee('No entries found.')
            ->assertSee('<a class="btn btn-outline-secondary" href="http://localhost/admin/audit" data-mh-target="listBar listResults listExport">Show all entries</a>', false);
    }

    public function test_a_value_pressed_in_a_row_filters_the_list_in_place_with_its_pill_and_export(): void
    {
        $this->signInHolding([self::VIEW, PermissionKey::ReportsReportRun->value]);
        $this->api->fallback('GET', '/api/v1/auditEntries', 200, self::entries([self::entry()]));
        $target = ListBar::FILTERED;
        $address = 'http://localhost/admin/audit?requestId='.A::id('request');

        $this->get('/admin/audit')->assertOk()->assertSee('<a href="'.$address.'" data-mh-target="'.$target.'">Everything done in the same step</a>', false);
        $parts = InPlace::parts((string) $this->get($address, InPlace::read($target))->assertOk()->getContent(), $target);

        $this->assertSame(['requestId' => A::id('request')], $this->api->callsTo('GET', '/api/v1/auditEntries')[1]['query']);
        $this->assertMatchesRegularExpression('#data-testid="pill-requestId".*?>Request id: '.A::id('request').'<#s', $parts['listBar']);
        $this->assertStringContainsString('Change person name', $parts['listResults']);
        $this->assertStringContainsString('name="parameters[requestId]" value="'.A::id('request').'"', $parts['listExport'], 'Export follows the filter.');
    }

    public function test_who_acted_why_and_through_what_are_said_in_words(): void
    {
        $this->signInHolding([self::VIEW]);
        $entry = self::entry();
        $entry['type'] = 'sensitiveRead';
        $entry['actor'] = ['type' => 'system', 'personId' => null, 'integrationKeyId' => null, 'forPersonId' => A::id('actor'), 'cause' => 'queuedJob:deliverWebhook'];
        $entry['credential'] = ['type' => 'link', 'scopes' => ['payLink'], 'personalToken' => null];
        $entry['record'] = ['type' => 'roleGrant', 'id' => A::id('record'), 'etag' => '"racdd92289ff88e98303d46577db84f06"', 'name' => null];
        $entry['operationId'] = null;
        $entry['changes'] = [['field' => 'active', 'auditClass' => 'ordinary', 'before' => true, 'after' => false]];
        $this->api->answer('GET', '/api/v1/auditEntries', 200, self::entries([$entry]));

        $response = $this->get('/admin/audit')->assertOk();

        $response->assertSee('>Sensitive details viewed</span>', false)->assertSee('The system')->assertSee('For <code>'.A::id('actor').'</code>', false);
        $response->assertSee('By a background task')->assertDontSee('queuedJob');
        $response->assertSee('With an emailed link, limited to a link to pay what is overdue')->assertDontSee('payLink');
        $response->assertSee('Role given to a person')->assertDontSee('>roleGrant<', false);
        $this->assertSame(['Active Yes → No'], self::changeItems((string) $response->getContent()));
    }

    public function test_an_entry_made_with_a_personal_token_names_the_token_which_lists_its_entries_as_a_filter(): void
    {
        $this->signInHolding([self::VIEW]);
        $entry = self::entry();
        $entry['credential'] = ['type' => 'personalToken', 'scopes' => ['everything'], 'personalToken' => ['id' => A::id('token'), 'etag' => '"rff378bfccf9af4cca5e8e405a184caa9"', 'name' => 'Calendar script']];
        $this->api->answer('GET', '/api/v1/auditEntries', 200, self::entries([$entry]));

        $html = (string) $this->get('/admin/audit')->assertOk()->getContent();

        $this->assertStringContainsString('<span data-testid="auditPersonalToken">with the token <a href="http://localhost/admin/audit?personalTokenId='.A::id('token').'" data-mh-target="listBar listResults listExport">Calendar script</a></span>', $html);
        $this->assertStringNotContainsString('With a personal access token', $html, 'The token\'s name says it once.');

        $this->api->answer('GET', '/api/v1/auditEntries', 200, self::entries([$entry]));
        $filtered = (string) $this->get('/admin/audit?personalTokenId='.A::id('token'))->assertOk()->getContent();

        $this->assertSame(['personalTokenId' => A::id('token')], $this->api->callsTo('GET', '/api/v1/auditEntries')[1]['query']);
        $this->assertMatchesRegularExpression('#data-testid="pill-personalTokenId".*?<summary class="mh-pill mh-pill--set"\s+aria-current="true"\s*>Done with the personal access token: '.A::id('token').'<#s', $filtered);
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
        $this->api->answer('GET', '/api/v1/auditEntries', 200, self::entries([$whole, $limited]));
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/personalTokenScopes', 200, A::personalTokenScopes());

        $response = $this->get('/admin/audit')->assertOk();

        $response->assertSeeInOrder([
            'Calendar script', 'data-testid="auditCredential">Everything they can do</div>',
            'Door script', 'data-testid="auditCredential">Money: read. Events: read and change, with their admin work.</div>',
        ], false);
        $response->assertDontSee('Limited to money read');
    }

    /**
     * A page of entries as the API answers it.
     *
     * @param  list<array<string, mixed>>  $items  The entries.
     * @param  ?string  $nextCursor  The next page's cursor; null for none.
     * @return array<string, mixed>
     */
    private static function entries(array $items, ?string $nextCursor = null): array
    {
        return [...A::list($items, $nextCursor), 'recordsNotFollowed' => 0];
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
            'actor' => ['type' => 'person', 'personId' => A::id('actor'), 'integrationKeyId' => null, 'forPersonId' => null, 'cause' => null],
            'credential' => ['type' => 'token', 'scopes' => ['everything'], 'personalToken' => null],
            'operationId' => 'changePersonName',
            'record' => ['type' => 'person', 'id' => A::id('record'), 'etag' => '"racdd92289ff88e98303d46577db84f06"', 'name' => null],
            'changes' => [
                ['field' => 'name', 'auditClass' => 'ordinary', 'before' => 'Old Name', 'after' => 'New Name'],
                ['field' => 'secondFactor', 'auditClass' => 'secret', 'before' => null, 'after' => null],
                ['field' => 'dateOfBirth', 'auditClass' => 'sensitive', 'before' => '1990-01-02', 'after' => '1990-02-01'],
                ['field' => 'phone', 'auditClass' => 'sensitive', 'before' => null, 'after' => null],
            ],
            'from' => ['statedAddress' => '198.51.100.7', 'connectionAddress' => '192.0.2.10', 'vouchedBy' => 'frontendKey', 'vouchingIntegrationKeyId' => A::id('key')],
            'requestId' => A::id('request'),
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
            'sort' => null, 'shared' => true, 'madeBy' => null, 'yours' => ['mayChange' => true], 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT,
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
