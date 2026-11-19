<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Support\Kit\NoPermission;
use Illuminate\Support\Carbon;

/**
 * The audit trail's screen (docs/design.md AUD-7, AUD-2) through the whole frontend, the API answering
 * as the contract describes listAuditEntries.
 */
final class AuditScreenTest extends SystemScreenTestCase
{
    private const string RECORD_ID = 'Record00000000000000000001';

    public function test_each_entry_shows_who_through_what_from_where_and_each_change_as_its_class_allows(): void
    {
        $this->signInHolding(PermissionKey::SystemAuditView);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/auditEntries', 200, ['items' => [self::entry()], 'nextCursor' => 'nextEntries', 'recordsNotFollowed' => 0]);

        $response = $this->get('/admin/audit')->assertOk();

        $response->assertSee('>Change</span>', false)->assertSee('<code>'.self::PERSON_ID.'</code>', false);
        $response->assertSee('<div class="small text-secondary" data-testid="auditCredential">Signed in</div>', false)->assertDontSee('everything');
        $response->assertSee('href="http://localhost/admin/audit?operationId=changePersonName">Change person name</a>', false)->assertDontSee('>changePersonName<', false);
        $response->assertSeeInOrder(['Change person name', 'Person', '<code>'.self::RECORD_ID.'</code>'], false);
        $response->assertSee('<strong>Name</strong>', false)->assertSee('Old Name → New Name');
        $items = self::changeItems((string) $response->getContent());
        $this->assertSame([
            'Name Old Name → New Name',
            'Second factor changed (a secret, never recorded)',
            'Date of birth 1990-01-02 → 1990-02-01 (sensitive)',
            'Phone changed (the values were removed, or you do not have permission to see them)',
        ], $items, 'Each change is drawn as its audit class allows, and a sensitive one with its values gone does not read as empty to empty.');
        $this->assertSame(['4 changes'], self::summaries((string) $response->getContent(), 'auditChanges'), 'The changes are folded under the entry, and the fold says how many it holds.');
        $response->assertSee('<td data-label="IP address">198.51.100.7</td>', false);
        $response->assertDontSee('192.0.2.10')->assertDontSee('frontendKey');
        $response->assertSeeInOrder(['<details data-testid="auditChanges">', '<a href="http://localhost/admin/audit?requestId=Request0000000000000000001">Everything done in the same step</a>', '</details>'], false);
        $response->assertSee('href="http://localhost/admin/audit?recordType=person&amp;recordId='.self::RECORD_ID.'"', false);
        $response->assertSee('href="http://localhost/admin/audit?cursor=nextEntries"', false);
        self::assertNothingInline($response);
    }

    public function test_the_search_sends_each_filter_and_its_times_in_utc(): void
    {
        $this->signInHolding(PermissionKey::SystemAuditView);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/auditEntries', 200, ['items' => [], 'nextCursor' => null, 'recordsNotFollowed' => 0]);
        $from = Carbon::now('America/New_York')->subDays(2)->setTime(8, 0);

        $this->get('/admin/audit?'.http_build_query([
            'from' => $from->format('Y-m-d\TH:i'),
            'actorPersonId' => self::PERSON_ID,
            'recordType' => 'person',
            'recordId' => self::RECORD_ID,
            'type' => 'sensitiveRead',
            'operationId' => 'readPerson',
            'requestId' => '',
        ]))->assertOk()->assertSee('No entries found.')->assertSee('id="audit-recordId" name="recordId" value="'.self::RECORD_ID.'"', false)->assertSee('id="audit-type-2" name="type" value="sensitiveRead" checked', false);

        $this->assertSame([
            'from' => $from->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            'actorPersonId' => self::PERSON_ID,
            'recordType' => 'person',
            'recordId' => self::RECORD_ID,
            'type' => 'sensitiveRead',
            'operationId' => 'readPerson',
        ], self::queryOf($this->sent('GET', '/api/v1/auditEntries')[0]));
    }

    public function test_the_entries_about_a_person_are_searched_by_their_id_and_kept_on_the_next_page(): void
    {
        $this->signInHolding(PermissionKey::SystemAuditView);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/auditEntries', 200, ['items' => [self::entry()], 'nextCursor' => 'nextEntries', 'recordsNotFollowed' => 0]);

        $response = $this->get('/admin/audit?aboutPersonId='.self::PERSON_ID)->assertOk();

        $this->assertSame(['aboutPersonId' => self::PERSON_ID], self::queryOf($this->sent('GET', '/api/v1/auditEntries')[0]));
        $response->assertSee('id="audit-aboutPersonId" name="aboutPersonId" value="'.self::PERSON_ID.'"', false);
        $response->assertSee('href="http://localhost/admin/audit?aboutPersonId='.self::PERSON_ID.'&amp;cursor=nextEntries"', false);
    }

    public function test_a_settings_entries_are_found_by_its_key_and_the_next_page_keeps_it(): void
    {
        $this->signInHolding(PermissionKey::SystemAuditView);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/auditEntries', 200, ['items' => [self::entry()], 'nextCursor' => 'nextEntries', 'recordsNotFollowed' => 0]);

        $response = $this->get('/admin/audit?settingKey=backupStaleAfterHours')->assertOk();

        $this->assertSame(['settingKey' => 'backupStaleAfterHours'], self::queryOf($this->sent('GET', '/api/v1/auditEntries')[0]));
        $response->assertSee('id="audit-settingKey" name="settingKey" value="backupStaleAfterHours"', false);
        $response->assertSee('href="http://localhost/admin/audit?settingKey=backupStaleAfterHours&amp;cursor=nextEntries"', false);
    }

    public function test_a_settings_key_and_the_person_an_entry_is_about_are_searched_together_and_both_kept(): void
    {
        $this->signInHolding(PermissionKey::SystemAuditView);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/auditEntries', 200, ['items' => [self::entry()], 'nextCursor' => 'nextEntries', 'recordsNotFollowed' => 0]);

        $response = $this->get('/admin/audit?settingKey=backupStaleAfterHours&aboutPersonId='.self::PERSON_ID)->assertOk();

        $this->assertSame(['aboutPersonId' => self::PERSON_ID, 'settingKey' => 'backupStaleAfterHours'], self::queryOf($this->sent('GET', '/api/v1/auditEntries')[0]));
        $response->assertSee('id="audit-settingKey" name="settingKey" value="backupStaleAfterHours"', false);
        $response->assertSee('id="audit-aboutPersonId" name="aboutPersonId" value="'.self::PERSON_ID.'"', false);
        $response->assertSee('href="http://localhost/admin/audit?settingKey=backupStaleAfterHours&amp;aboutPersonId='.self::PERSON_ID.'&amp;cursor=nextEntries"', false);
    }

    public function test_the_next_page_is_asked_with_the_cursor_as_the_cursor(): void
    {
        $this->signInHolding(PermissionKey::SystemAuditView);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/auditEntries', 200, ['items' => [], 'nextCursor' => null, 'recordsNotFollowed' => 0]);

        $this->get('/admin/audit?recordType=person&recordId='.self::RECORD_ID.'&cursor=theNextPage')->assertOk();

        $this->assertSame(['recordType' => 'person', 'recordId' => self::RECORD_ID, 'cursor' => 'theNextPage'], self::queryOf($this->sent('GET', '/api/v1/auditEntries')[0]));
    }

    public function test_a_time_that_cannot_be_read_is_marked_and_nothing_is_searched(): void
    {
        $this->signInHolding(PermissionKey::SystemAuditView);
        $this->organizationIn();

        $response = $this->get('/admin/audit?to=not+a+time')->assertStatus(400);

        $response->assertSee('This is not a date and time.')->assertSee('is-invalid', false);
        $this->assertSame([], $this->sent('GET', '/api/v1/auditEntries'));
    }

    public function test_a_filter_the_api_finds_at_fault_is_marked_in_its_words(): void
    {
        $this->signInHolding(PermissionKey::SystemAuditView);
        $this->organizationIn();
        $this->refuse('GET', '/api/v1/auditEntries', 400, 'malformed', 'Check the search.', ['recordId' => 'This is not an id.']);

        $response = $this->get('/admin/audit?recordId=short')->assertStatus(400);

        $response->assertSee('Check the search.')->assertSee('This is not an id.')->assertSee('id="audit-recordId-error"', false);
    }

    public function test_a_person_the_api_refuses_sees_its_words_and_no_menu_entry(): void
    {
        $this->signInHolding(PermissionKey::SystemJobView);
        $this->organizationIn();
        $this->refuse('GET', '/api/v1/auditEntries', 403, 'permissionMissing', 'You may not read the audit trail.');

        $response = $this->get('/admin/audit')->assertForbidden();

        $response->assertSee('You may not read the audit trail.')->assertSee('aria-disabled="true" title="'.NoPermission::WORDS.'"><span class="nav-link-title">Audit trail</span>', false);
    }

    public function test_the_menu_offers_the_audit_trail_to_a_person_who_may_read_it(): void
    {
        $this->signInHolding(PermissionKey::SystemAuditView);
        $this->homeWithNoQueues();
        $this->get('/admin')->assertOk()->assertSee('<span class="nav-link-title">Audit trail</span>', false);
    }

    /**
     * An entry as the API answers it: a change of a person's name, and of a secret field.
     *
     * @return array<string, mixed>
     */
    private static function entry(): array
    {
        return [
            'id' => 'Entry000000000000000000001',
            'at' => gmdate('Y-m-d\TH:i:s\Z', time() - 300),
            'type' => 'change',
            'actor' => ['type' => 'person', 'personId' => self::PERSON_ID, 'integrationKeyId' => null, 'forPersonId' => null, 'cause' => null],
            'credential' => ['type' => 'token', 'scope' => 'everything'],
            'operationId' => 'changePersonName',
            'record' => ['type' => 'person', 'id' => self::RECORD_ID],
            'changes' => [
                ['field' => 'name', 'auditClass' => 'ordinary', 'before' => 'Old Name', 'after' => 'New Name'],
                ['field' => 'secondFactor', 'auditClass' => 'secret', 'before' => null, 'after' => null],
                ['field' => 'dateOfBirth', 'auditClass' => 'sensitive', 'before' => '1990-01-02', 'after' => '1990-02-01'],
                ['field' => 'phone', 'auditClass' => 'sensitive', 'before' => null, 'after' => null],
            ],
            'from' => ['statedAddress' => '198.51.100.7', 'connectionAddress' => '192.0.2.10', 'vouchedBy' => 'frontendKey', 'vouchingIntegrationKeyId' => 'Key0000000000000000000001'],
            'requestId' => 'Request0000000000000000001',
        ];
    }

    public function test_an_empty_trail_says_so_and_a_search_that_finds_nothing_leads_back_to_every_entry(): void
    {
        $this->signInHolding(PermissionKey::SystemAuditView);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/auditEntries', 200, ['items' => [], 'nextCursor' => null, 'recordsNotFollowed' => 0]);

        $this->get('/admin/audit')->assertOk()->assertSee('No entries found.')->assertDontSee('Show all entries');
        $this->get('/admin/audit?type=security')->assertOk()->assertSee('No entries found.')
            ->assertSee('<a class="btn btn-outline-secondary" href="http://localhost/admin/audit">Show all entries</a>', false);
    }

    public function test_the_ids_an_entry_sets_by_its_links_have_no_field_until_they_are_set(): void
    {
        $this->signInHolding(PermissionKey::SystemAuditView);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/auditEntries', 200, ['items' => [], 'nextCursor' => null, 'recordsNotFollowed' => 0]);

        $this->get('/admin/audit')->assertOk()->assertDontSee('name="recordId"', false)->assertDontSee('name="requestId"', false)->assertSee('name="recordType"', false);
        $this->get('/admin/audit')->assertOk()->assertSee('Entry type')->assertSee('Record type');
        $this->get('/admin/audit?requestId=Request0000000000000000001')->assertOk()->assertSee('id="audit-requestId" name="requestId" value="Request0000000000000000001"', false);
    }

    public function test_who_acted_why_and_through_what_are_said_in_words(): void
    {
        $this->signInHolding(PermissionKey::SystemAuditView);
        $this->organizationIn();
        $entry = self::entry();
        $entry['type'] = 'sensitiveRead';
        $entry['actor'] = ['type' => 'system', 'personId' => null, 'integrationKeyId' => null, 'forPersonId' => self::PERSON_ID, 'cause' => 'queuedJob:deliverWebhook'];
        $entry['credential'] = ['type' => 'link', 'scope' => 'payLink'];
        $entry['record'] = ['type' => 'roleGrant', 'id' => self::RECORD_ID];
        $entry['operationId'] = null;
        $entry['changes'] = [['field' => 'active', 'auditClass' => 'ordinary', 'before' => true, 'after' => false]];
        $this->answer('GET', '/api/v1/auditEntries', 200, ['items' => [$entry], 'nextCursor' => null, 'recordsNotFollowed' => 0]);

        $response = $this->get('/admin/audit')->assertOk();

        $response->assertSee('>Sensitive details viewed</span>', false)->assertSee('The system')->assertSee('For <code>'.self::PERSON_ID.'</code>', false);
        $response->assertSee('By a background task')->assertDontSee('queuedJob');
        $response->assertSee('With an emailed link, limited to a link to pay what is overdue')->assertDontSee('payLink');
        $response->assertSee('Role given to a person')->assertDontSee('>roleGrant<', false);
        $this->assertSame(['Active Yes → No'], self::changeItems((string) $response->getContent()));
        $response->assertSee('<span>Sensitive details viewed</span>', false);
    }

    /**
     * The words of each fold's summary that a page draws, for the folds of one type.
     *
     * @param  string  $html  The page.
     * @param  string  $testId  The folds' test id.
     * @return list<string>
     */
    private static function summaries(string $html, string $testId): array
    {
        preg_match_all('#<details data-testid="'.$testId.'">\s*<summary[^>]*>(.*?)</summary>#s', $html, $found);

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
}
