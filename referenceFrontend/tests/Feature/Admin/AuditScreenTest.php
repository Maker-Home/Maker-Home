<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use Illuminate\Support\Carbon;

/**
 * The audit trail's screen (docs/design.md AUD-7, AUD-2) through the whole frontend, the API answering
 * as the designed contract describes listAuditEntries.
 */
final class AuditScreenTest extends SystemScreenTestCase
{
    private const string RECORD_ID = 'Record00000000000000000001';

    public function test_each_entry_shows_who_through_what_from_where_and_each_change_as_its_class_allows(): void
    {
        $this->signInHolding(PermissionKey::SystemAuditView);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/auditEntries', 200, ['items' => [self::entry()], 'nextCursor' => 'nextEntries']);

        $response = $this->get('/admin/audit')->assertOk();

        $response->assertSee('change')->assertSee('person')->assertSee('<code>'.self::PERSON_ID.'</code>', false);
        $response->assertSee('through changePersonName')->assertSee('scope everything');
        $response->assertSee('<code>name</code>', false)->assertSee('Old Name → New Name');
        $response->assertSee('changed (a secret: its value is never kept)')->assertDontSee('theSecretBefore');
        $response->assertSee('Stated: 198.51.100.7')->assertSee('Vouched by: frontendKey');
        $response->assertSee('href="http://localhost/admin/audit?recordKind=person&amp;recordId='.self::RECORD_ID.'"', false);
        $response->assertSee('href="http://localhost/admin/audit?cursor=nextEntries"', false);
        self::assertNothingInline($response);
    }

    public function test_the_search_sends_each_filter_and_its_times_in_utc(): void
    {
        $this->signInHolding(PermissionKey::SystemAuditView);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/auditEntries', 200, ['items' => [], 'nextCursor' => null]);
        $from = Carbon::now('America/New_York')->subDays(2)->setTime(8, 0);

        $this->get('/admin/audit?'.http_build_query([
            'from' => $from->format('Y-m-d\TH:i'),
            'actorPersonId' => self::PERSON_ID,
            'recordKind' => 'person',
            'recordId' => self::RECORD_ID,
            'kind' => 'sensitiveRead',
            'operationId' => 'readPerson',
            'requestId' => '',
        ]))->assertOk()->assertSee('No entry on this page.');

        $this->assertSame([
            'from' => $from->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            'actorPersonId' => self::PERSON_ID,
            'recordKind' => 'person',
            'recordId' => self::RECORD_ID,
            'kind' => 'sensitiveRead',
            'operationId' => 'readPerson',
        ], self::queryOf($this->sent('GET', '/api/v1/auditEntries')[0]));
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

        $response->assertSee('You may not read the audit trail.')->assertDontSee('<span class="nav-link-title">Audit trail</span>', false);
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
            'kind' => 'change',
            'actor' => ['kind' => 'person', 'personId' => self::PERSON_ID, 'integrationKeyId' => null, 'forPersonId' => null, 'cause' => null],
            'credential' => ['kind' => 'token', 'scope' => 'everything'],
            'operationId' => 'changePersonName',
            'record' => ['kind' => 'person', 'id' => self::RECORD_ID],
            'changes' => [
                ['field' => 'name', 'auditClass' => 'ordinary', 'before' => 'Old Name', 'after' => 'New Name'],
                ['field' => 'secondFactor', 'auditClass' => 'secret', 'before' => null, 'after' => null],
            ],
            'from' => ['statedAddress' => '198.51.100.7', 'connectionAddress' => '192.0.2.10', 'vouchedBy' => 'frontendKey', 'vouchingIntegrationKeyId' => 'Key0000000000000000000001'],
            'requestId' => 'Request0000000000000000001',
        ];
    }
}
