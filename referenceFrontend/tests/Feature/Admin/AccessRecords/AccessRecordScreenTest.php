<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\AccessRecords;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\AccessRecords\AccessRecordList;
use App\Services\Admin\Reauthentications;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Kit\NoPermission;
use Carbon\CarbonImmutable;
use Tests\Feature\Admin\IntegrationScreenTestCase;

/**
 * The access record's screen (docs/design.md ACC-13, SEC-8, SEC-59, ADM-1): the checks listed newest first
 * as the API answers them, under the list's bar drawn from what the list declares, with When, Allowed and
 * Reason shown from the start and the person, tool, area and hardware under Add filter, each left out
 * without the permission that shows it; each day sent as the moment it begins, a row's link drawing its
 * pill, a mended address, one page read for each page drawn, the reauthentication the read asks for, a
 * person, tool, area or hardware the API gave as null not shown, a refusal above the checks in the API's
 * words, the menu entry offered only to a person who may read it, and a check that was only asked tagged
 * Ask, listed by the Action filter as the bar's other filters are, and a door kept unlocked for a session
 * tagged Unlocked with its session and until when.
 */
final class AccessRecordScreenTest extends IntegrationScreenTestCase
{
    private const string PATH = '/api/v1/accessRecords';

    private const string PERSON = 'SamplePersonId00000001';

    private const string TOOL = 'SampleToolId0000000001';

    private const string AREA = 'SampleAreaId0000000001';

    private const string HARDWARE = 'SampleHardwareId000001';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The bar reads the saved views of the list's report; none are scripted but where a test says so.
        $this->api->always('GET', '/api/v1/savedViews', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
    }

    public function test_the_checks_are_listed_with_their_words_and_paged_on(): void
    {
        $this->holding(PermissionKey::AccessAccessRecordView, PermissionKey::AccessToolSessionView);
        $this->api->respond('GET', self::PATH, 200, ['items' => [
            self::record('RecordId00000000000001', '-5 minutes', allowed: false, reason: 'membershipLapsed'),
            self::record('RecordId00000000000002', '-1 hour', tool: null),
        ], 'previousCursor' => null, 'nextCursor' => 'nextRecords']);

        $response = $this->get('/admin/accessRecords');

        $response->assertOk();
        self::assertAnAdminPage($response);
        self::assertMenuOffers($response, 'Access record', true);
        $response->assertSeeInOrder(['>Time</th>', '>Person</th>', '>Place</th>', '>Result</th>', '>Reason</th>', '>Agreements not asked</th>', '>Credential</th>', '>Hardware</th>'], false);
        $response->assertSeeInOrder([self::shown('-5 minutes'), 'Sample Member', 'Laser engraver', 'Refused', 'Membership lapsed', 'Badge', 'Bench reader']);
        $response->assertSeeInOrder([self::shown('-1 hour'), 'Sample Member', 'Wood shop', 'Allowed', '—', 'Badge', 'Bench reader']);
        $response->assertSee('href="http://localhost/admin/accessRecords?personId='.self::PERSON.'"', false);
        $response->assertSee('href="http://localhost/admin/accessRecords?toolId='.self::TOOL.'"', false);
        $response->assertSee('href="http://localhost/admin/accessRecords?areaId='.self::AREA.'"', false);
        $response->assertSee('href="http://localhost/admin/accessRecords?hardwareId='.self::HARDWARE.'"', false);
        $response->assertSee('href="http://localhost/admin/accessRecords?cursor=nextRecords"', false);
        $this->assertStringNotContainsString('membershipLapsed', $this->rowOf((string) $response->getContent(), 'RecordId00000000000001'), 'A reason is shown in words, never as its value.');
        $this->assertSame(['returnTotalSize' => 'true'], $this->onlyCallTo('GET', self::PATH)['query'], 'One page of the list is read, with no filter.');
        $called = array_values(array_unique(array_map(static fn (array $call): string => $call['method'].' '.$call['path'], $this->api->calls)));
        sort($called);
        $this->assertSame(['GET /api/v1/accessRecords', 'GET /api/v1/organization', 'GET /api/v1/savedViews', 'GET /api/v1/tokens/current'], $called, 'The page asks for the list, the saved views of its report and its frame alone.');
    }

    public function test_the_access_record_registers_its_lists_declaration(): void
    {
        $this->assertEquals(AccessRecordList::declaration(), app(ListRegistry::class)->named(AccessRecordList::ROUTE, AccessRecordList::OPERATION));
    }

    public function test_when_allowed_and_reason_are_on_the_bar_from_the_start_not_set_and_the_rest_under_add_filter(): void
    {
        $this->holding(PermissionKey::AccessAccessRecordView, PermissionKey::AccessToolSessionView, PermissionKey::AccessToolView, PermissionKey::AccessAreaView, PermissionKey::AccessHardwareView, PermissionKey::AccessHardwareReleaseView);
        $this->api->respond('GET', self::PATH, 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $html = (string) $this->get('/admin/accessRecords')->assertOk()->getContent();

        $form = self::between($html, '<form method="get" action="http://localhost/admin/accessRecords"', '</form>');
        $at = 0;
        foreach (['checkedAtFrom' => 'When', 'allowed' => 'Allowed', 'reason' => 'Reason', 'action' => 'Action'] as $field => $label) {
            $this->assertMatchesRegularExpression('#data-testid="pill-'.$field.'".*?<summary class="btn mh-btn--soft mh-pill">'.$label.'<#s', $form, $label.' is shown, not set.');
            $this->assertGreaterThan($at, (int) strpos($form, 'pill-'.$field), 'In the order the list declares.');
            $at = (int) strpos($form, 'pill-'.$field);
        }
        $this->assertStringContainsString('<label class="form-label" for="bar-checkedAtBefore">Before</label>', $form);
        $this->assertMatchesRegularExpression('#name="allowed" value="yes"\s*>\s*<span>Yes</span>#', $form);
        $this->assertMatchesRegularExpression('#name="allowed" value="no"\s*>\s*<span>No</span>#', $form);
        $this->assertMatchesRegularExpression('#name="reason" value="membershipLapsed"\s*>\s*<span>Membership lapsed</span>#', $form, 'A reason in the words the rows read.');
        $more = self::between($form, 'data-testid="addFilter"', '</details>');
        $at = 0;
        foreach (['personId' => 'Person', 'toolId' => 'Tool', 'areaId' => 'Area', 'hardwareId' => 'Hardware', 'agreementsNotAsked' => 'Agreements not asked'] as $field => $label) {
            $here = strpos($more, 'data-testid="more-'.$field.'" data-mh-add="'.$field.'" data-label="'.$label.'"');
            $this->assertNotFalse($here, $label.' is under Add filter.');
            $this->assertGreaterThan($at, $here);
            $at = $here;
        }
        $this->assertStringContainsString('data-testid="views"', $html, 'Views holds the saved views of the list\'s report.');
        foreach (['data-testid="listSearch"', 'data-testid="sort"', 'data-testid="clearAll"', 'accessRecordFilters', 'own time zone', 'Show all scans'] as $none) {
            $this->assertStringNotContainsString($none, $html, 'No search, no order, nothing to clear, and nothing of the old filters.');
        }
    }

    public function test_tool_area_and_hardware_are_drawn_disabled_on_the_bar_without_the_permission_that_shows_them(): void
    {
        $this->holding(PermissionKey::AccessAccessRecordView, PermissionKey::AccessToolSessionView);
        $this->api->always('GET', self::PATH, 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $html = (string) $this->get('/admin/accessRecords')->assertOk()->getContent();
        $this->get('/admin/accessRecords?toolId='.self::TOOL)->assertStatus(303)->assertRedirect('http://localhost/admin/accessRecords');

        $this->assertStringContainsString('data-testid="more-personId"', $html);
        foreach (['toolId', 'areaId', 'hardwareId'] as $field) {
            $this->assertStringContainsString('disabled title="'.NoPermission::WORDS.'" data-testid="more-'.$field.'"', $html, 'A field the person is not shown is drawn disabled under Add filter.');
        }
        $this->assertCount(1, $this->api->callsTo('GET', self::PATH), 'The address that names a field the person is not shown is mended before the list is read.');
    }

    public function test_a_filter_under_add_filter_is_sent_by_apply_with_the_others_and_drawn_as_its_pill(): void
    {
        $this->holding(PermissionKey::AccessAccessRecordView, PermissionKey::AccessToolSessionView);
        $this->api->respond('GET', self::PATH, 200, ['items' => [self::record('RecordId00000000000001', '-5 minutes', allowed: false, reason: 'outOfService')], 'previousCursor' => null, 'nextCursor' => 'nextRecords']);

        $html = (string) $this->get('/admin/accessRecords?allowed=no&reason=outOfService&personId='.self::PERSON)->assertOk()->getContent();

        $this->assertSame(['personId' => self::PERSON, 'allowed' => 'false', 'reason' => 'outOfService', 'returnTotalSize' => 'true'], $this->onlyCallTo('GET', self::PATH)['query']);
        $this->assertMatchesRegularExpression('#data-testid="pill-personId".*?<summary class="btn mh-btn--soft mh-pill mh-pill--set"\s+aria-current="true"\s*>Person: '.self::PERSON.'<#s', $html);
        $this->assertStringContainsString('>Allowed: No<', $html);
        $this->assertStringContainsString('>Reason: Out of service<', $html);
        $this->assertStringNotContainsString('data-testid="more-personId"', $html, 'A filter set is a pill, no longer under Add filter.');
        $this->assertStringContainsString('href="http://localhost/admin/accessRecords?allowed=no&amp;reason=outOfService&amp;personId='.self::PERSON.'&amp;cursor=nextRecords"', $html, 'The next page keeps the filters.');
        $this->assertStringContainsString('href="http://localhost/admin/accessRecords" data-mh-tour-target="barClearAll" data-mh-target="listBar listResults" data-testid="clearAll"', $html);
    }

    public function test_a_check_that_let_in_a_member_the_agreements_were_not_asked_of_says_so_and_the_filter_is_sent(): void
    {
        $this->holding(PermissionKey::AccessAccessRecordView, PermissionKey::AccessToolSessionView);
        $this->api->respond('GET', self::PATH, 200, ['items' => [
            self::record('RecordId00000000000001', '-5 minutes', agreementsNotAsked: true),
            self::record('RecordId00000000000002', '-1 hour'),
        ], 'previousCursor' => null, 'nextCursor' => null]);

        $html = (string) $this->get('/admin/accessRecords?agreementsNotAsked=yes')->assertOk()->getContent();

        $this->assertSame(['agreementsNotAsked' => 'true', 'returnTotalSize' => 'true'], $this->onlyCallTo('GET', self::PATH)['query']);
        $this->assertStringContainsString('>Agreements not asked: Yes<', $html);
        $this->assertMatchesRegularExpression('#data-testid="accessRecordAgreementsNotAsked"[^>]*>Yes</td>#', $this->rowOf($html, 'RecordId00000000000001'));
        $this->assertMatchesRegularExpression('#data-testid="accessRecordAgreementsNotAsked"[^>]*></td>#', $this->rowOf($html, 'RecordId00000000000002'));
    }

    public function test_when_is_sent_as_the_moments_its_days_begin_in_the_organizations_zone(): void
    {
        $this->travelTo(new \DateTimeImmutable('2030-01-15T12:00:00Z'));
        $this->holding(PermissionKey::AccessAccessRecordView, PermissionKey::AccessToolSessionView);
        $this->api->respond('GET', self::PATH, 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $html = (string) $this->get('/admin/accessRecords?checkedAtFrom=2030-01-01&checkedAtBefore=2030-02-01')->assertOk()->getContent();

        $this->assertSame(['checkedAtFrom' => '2030-01-01T05:00:00Z', 'checkedAtBefore' => '2030-02-01T05:00:00Z', 'returnTotalSize' => 'true'], $this->onlyCallTo('GET', self::PATH)['query'], 'A day is the moment it begins in the organization\'s time zone.');
        $this->assertStringContainsString('>When: Jan 1 – Jan 31<', $html);
    }

    public function test_each_link_of_a_row_opens_the_list_with_its_filter_drawn_as_a_pill(): void
    {
        $this->holding(PermissionKey::AccessAccessRecordView, PermissionKey::AccessToolSessionView, PermissionKey::AccessToolView, PermissionKey::AccessAreaView, PermissionKey::AccessHardwareView, PermissionKey::AccessHardwareReleaseView);
        $this->api->always('GET', self::PATH, 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $links = ['personId' => ['Person', self::PERSON], 'toolId' => ['Tool', self::TOOL], 'areaId' => ['Area', self::AREA], 'hardwareId' => ['Hardware', self::HARDWARE]];

        foreach ($links as $field => [$label, $id]) {
            $this->get('/admin/accessRecords?'.$field.'='.$id)->assertOk()->assertSee('>'.$label.': '.$id.'<', false);
        }

        $this->assertSame(array_map(static fn (array $link): array => [array_search($link, $links, true) => $link[1], 'returnTotalSize' => 'true'], array_values($links)), array_column($this->api->callsTo('GET', self::PATH), 'query'));
    }

    public function test_an_address_the_reader_mends_is_answered_with_a_redirect_before_anything_is_read(): void
    {
        $this->holding(PermissionKey::AccessAccessRecordView, PermissionKey::AccessToolSessionView);

        $this->get('/admin/accessRecords?checkedAtFrom=2030-01-01T08:00&allowed=true&reason=bogus&personId=&bogus=1')->assertStatus(303)->assertRedirect('http://localhost/admin/accessRecords');
        $this->get('/admin/accessRecords?allowed=false&reason=outOfService')->assertStatus(303)->assertRedirect('http://localhost/admin/accessRecords?reason=outOfService');

        $this->assertSame([], $this->api->callsTo('GET', self::PATH), 'The list is asked only at the address as mended.');
    }

    public function test_a_scan_off_reads_ended_and_not_refused(): void
    {
        $this->holding(PermissionKey::AccessAccessRecordView, PermissionKey::AccessToolSessionView);
        $this->api->respond('GET', self::PATH, 200, ['items' => [
            self::record('RecordId00000000000004', '-2 minutes', allowed: false, reason: 'sessionEnded'),
        ], 'previousCursor' => null, 'nextCursor' => null]);

        $response = $this->get('/admin/accessRecords');

        $response->assertOk();
        $row = $this->rowOf((string) $response->getContent(), 'RecordId00000000000004');
        $this->assertStringContainsString('Ended', $row);
        $this->assertStringContainsString('Session ended', $row);
        $this->assertStringNotContainsString('Refused', $row, 'A scan off ends a session: nobody was refused.');
    }

    public function test_a_row_draws_no_person_place_credential_or_hardware_the_api_did_not_give(): void
    {
        $this->holding(PermissionKey::AccessAccessRecordView, PermissionKey::AccessToolSessionView);
        $this->api->respond('GET', self::PATH, 200, ['items' => [
            self::record('RecordId00000000000003', '-2 minutes', allowed: false, reason: 'credentialUnknown', person: null, tool: null, area: null, hardware: null, credentialType: null),
        ], 'previousCursor' => null, 'nextCursor' => null]);

        $response = $this->get('/admin/accessRecords');

        $response->assertOk();
        $row = $this->rowOf((string) $response->getContent(), 'RecordId00000000000003');
        $this->assertStringContainsString('Unknown credential', $row);
        $this->assertStringContainsString('Refused', $row);
        foreach (['Sample Member', 'Laser engraver', 'Wood shop', 'Bench reader', 'Badge', 'href='] as $absent) {
            $this->assertStringNotContainsString($absent, $row, 'Nothing the API gave as null is drawn.');
        }
        $this->assertSame(3, substr_count($row, '<span class="text-secondary">—</span>'), 'The person, the place and the hardware are each a dash.');
    }

    public function test_an_asks_row_carries_the_ask_tag_and_a_starts_does_not(): void
    {
        $this->holding(PermissionKey::AccessAccessRecordView, PermissionKey::AccessToolSessionView);
        $this->api->respond('GET', self::PATH, 200, ['items' => [
            self::record('RecordId00000000000005', '-1 minute', action: 'ask'),
            self::record('RecordId00000000000006', '-2 minutes'),
        ], 'previousCursor' => null, 'nextCursor' => null]);

        $html = (string) $this->get('/admin/accessRecords')->assertOk()->getContent();

        $this->assertStringContainsString('<span class="badge bg-secondary-lt" data-testid="accessRecordAsk">Ask</span>', $this->rowOf($html, 'RecordId00000000000005'));
        $this->assertStringNotContainsString('accessRecordAsk', $this->rowOf($html, 'RecordId00000000000006'));
    }

    public function test_an_ask_about_a_person_draws_nothing_for_the_credential_it_had_none_of(): void
    {
        $this->holding(PermissionKey::AccessAccessRecordView, PermissionKey::AccessToolSessionView);
        $this->api->respond('GET', self::PATH, 200, ['items' => [
            self::record('RecordId00000000000007', '-1 minute', credentialType: null, action: 'ask'),
        ], 'previousCursor' => null, 'nextCursor' => null]);

        $row = $this->rowOf((string) $this->get('/admin/accessRecords')->assertOk()->getContent(), 'RecordId00000000000007');

        $this->assertMatchesRegularExpression('#<td data-testid="accessRecordCredential"[^>]*></td>#', $row, 'No credential was shown, so nothing is drawn, not a dash.');
        $this->assertStringContainsString('Allowed', $row);
    }

    public function test_the_action_filter_is_sent_and_drawn_chosen_from_the_address(): void
    {
        $this->holding(PermissionKey::AccessAccessRecordView, PermissionKey::AccessToolSessionView);
        $this->api->respond('GET', self::PATH, 200, ['items' => [self::record('RecordId00000000000005', '-1 minute', action: 'ask')], 'previousCursor' => null, 'nextCursor' => 'nextRecords']);

        $html = (string) $this->get('/admin/accessRecords?action=ask')->assertOk()->getContent();

        $this->assertSame(['action' => 'ask', 'returnTotalSize' => 'true'], $this->onlyCallTo('GET', self::PATH)['query']);
        $this->assertStringContainsString('>Action: Ask<', $html);
        $this->assertMatchesRegularExpression('#name="action" value="start"\s*>\s*<span>Start</span>#', $html);
        $this->assertStringContainsString('href="http://localhost/admin/accessRecords?action=ask&amp;cursor=nextRecords"', $html, 'The next page keeps the filter.');
    }

    public function test_an_unlock_entry_carries_the_unlocked_tag_and_names_its_event_with_a_link_or_says_until_when_alone(): void
    {
        $this->holding(PermissionKey::AccessAccessRecordView, PermissionKey::AccessToolSessionView);
        $until = self::at('+2 hours');
        $unlock = ['person' => null, 'tool' => null, 'credentialType' => null, 'unlockedUntil' => $until];
        $this->api->respond('GET', self::PATH, 200, ['items' => [
            ['etag' => '"rc2d1f56c0f721571b9055e0fbb9866b5"', ...self::record('RecordId00000000000008', '-1 minute', action: 'unlock'), ...$unlock, 'session' => ['id' => 'SampleEventId000000001', 'etag' => '"r0bd6f71fd676b9ac112fd94eaade2c61"', 'name' => 'Open shop night']],
            ['etag' => '"r834ae3756cd6a4448a5060c1c357fa73"', ...self::record('RecordId00000000000009', '-2 minutes', action: 'unlock'), ...$unlock],
        ], 'previousCursor' => null, 'nextCursor' => null]);

        $html = (string) $this->get('/admin/accessRecords')->assertOk()->getContent();

        $time = CarbonImmutable::parse($until)->setTimezone(self::ZONE)->format('g:i A');
        $named = $this->rowOf($html, 'RecordId00000000000008');
        $this->assertStringContainsString('<span class="badge bg-warning-lt" data-testid="accessRecordUnlock">Unlocked</span>', $named);
        $this->assertStringContainsString('data-testid="accessRecordUnlockAnswer">For <a href="http://localhost/admin/sessions/SampleEventId000000001">Open shop night</a> until '.$time.'</span>', $named);
        $this->assertStringNotContainsString('Allowed', $named, 'The tag stands in place of the result.');
        $this->assertMatchesRegularExpression('#data-testid="accessRecordPerson"[^>]*>\s*<span class="text-secondary">—</span>#', $named);
        $this->assertStringContainsString('data-testid="accessRecordUnlockAnswer">Until '.$time.'</span>', $this->rowOf($html, 'RecordId00000000000009'), 'A session the caller may not read is not named.');
    }

    public function test_an_admins_unlock_entry_names_who_unlocked_it_a_person_linked_to_their_page_or_a_key_by_its_name(): void
    {
        $until = self::at('+1 hour');
        $unlock = ['person' => null, 'tool' => null, 'credentialType' => null, 'unlockedUntil' => $until];
        $items = [
            ['etag' => '"r4f0c1d2e3a4b5c6d7e8f90a1b2c3d4e5"', ...self::record('RecordId00000000000010', '-1 minute', action: 'unlock'), ...$unlock, 'unlockedBy' => ['id' => 'AdminPersonIdAdmin0001', 'etag' => '"r5a6b7c8d9e0f1a2b3c4d5e6f7a8b9c0d"', 'name' => 'Sample Admin']],
            ['etag' => '"r6b7c8d9e0f1a2b3c4d5e6f7a8b9c0d1e"', ...self::record('RecordId00000000000011', '-2 minutes', action: 'unlock'), ...$unlock, 'unlockedByIntegrationKey' => ['id' => 'IntegrationKeyId000001', 'etag' => '"r7c8d9e0f1a2b3c4d5e6f7a8b9c0d1e2f"', 'name' => 'Front desk system']],
        ];
        $time = CarbonImmutable::parse($until)->setTimezone(self::ZONE)->format('g:i A');
        $this->holding(PermissionKey::AccessAccessRecordView, PermissionKey::AccessToolSessionView, PermissionKey::MembersPersonView);
        $this->api->respond('GET', self::PATH, 200, ['items' => $items, 'previousCursor' => null, 'nextCursor' => null]);

        $html = (string) $this->get('/admin/accessRecords')->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="accessRecordUnlockAnswer">By <a href="http://localhost/admin/people/AdminPersonIdAdmin0001">Sample Admin</a> until '.$time.'</span>', $this->rowOf($html, 'RecordId00000000000010'));
        $this->assertStringContainsString('data-testid="accessRecordUnlockAnswer">By Front desk system until '.$time.'</span>', $this->rowOf($html, 'RecordId00000000000011'));
    }

    public function test_who_unlocked_is_a_plain_name_for_an_admin_who_may_not_open_their_page(): void
    {
        $until = self::at('+1 hour');
        $this->holding(PermissionKey::AccessAccessRecordView, PermissionKey::AccessToolSessionView);
        $this->api->respond('GET', self::PATH, 200, ['items' => [
            ['etag' => '"r4f0c1d2e3a4b5c6d7e8f90a1b2c3d4e5"', ...self::record('RecordId00000000000010', '-1 minute', action: 'unlock'), 'person' => null, 'tool' => null, 'credentialType' => null, 'unlockedUntil' => $until, 'unlockedBy' => ['id' => 'AdminPersonIdAdmin0001', 'etag' => '"r5a6b7c8d9e0f1a2b3c4d5e6f7a8b9c0d"', 'name' => 'Sample Admin']],
        ], 'previousCursor' => null, 'nextCursor' => null]);

        $html = (string) $this->get('/admin/accessRecords')->assertOk()->getContent();

        $time = CarbonImmutable::parse($until)->setTimezone(self::ZONE)->format('g:i A');
        $this->assertStringContainsString('data-testid="accessRecordUnlockAnswer">By Sample Admin until '.$time.'</span>', $this->rowOf($html, 'RecordId00000000000010'));
    }

    public function test_the_action_filter_offers_unlocked_after_start_and_ask_and_sends_it(): void
    {
        $this->holding(PermissionKey::AccessAccessRecordView, PermissionKey::AccessToolSessionView);
        $this->api->respond('GET', self::PATH, 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $html = (string) $this->get('/admin/accessRecords?action=unlock')->assertOk()->getContent();

        $this->assertSame(['action' => 'unlock', 'returnTotalSize' => 'true'], $this->onlyCallTo('GET', self::PATH)['query']);
        $this->assertStringContainsString('>Action: Unlocked<', $html);
        $this->assertMatchesRegularExpression('#<span>Start</span>.*<span>Ask</span>.*<span>Unlocked</span>#s', $html);
    }

    public function test_a_saved_view_keeps_the_action_filter(): void
    {
        $this->holding(PermissionKey::AccessAccessRecordView, PermissionKey::AccessToolSessionView);
        $this->api->always('GET', self::PATH, 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->api->always('GET', '/api/v1/savedViews', 200, ['items' => [[
            'id' => 'SavedViewId00000000001', 'etag' => '"rf009665e68fd21b4f056b917b8be49d6"', 'reportKey' => AccessRecordList::REPORT, 'name' => 'Asks only', 'groupBy' => null,
            'parameters' => ['action' => 'ask'], 'sort' => null, 'shared' => true, 'madeBy' => null, 'yours' => ['mayChange' => true, 'mayRemove' => true], 'createdAt' => self::at('-1 day'), 'updatedAt' => self::at('-1 day'),
        ]], 'previousCursor' => null, 'nextCursor' => null]);

        $html = (string) $this->get('/admin/accessRecords')->assertOk()->getContent();
        $open = (string) $this->get('/admin/accessRecords?action=ask&view=SavedViewId00000000001')->assertOk()->getContent();

        $this->assertStringContainsString('href="http://localhost/admin/accessRecords?action=ask&amp;view=SavedViewId00000000001"', $html);
        $this->assertStringContainsString('View: Asks only<', $open);
        $this->assertSame(['action' => 'ask', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::PATH)[1]['query']);
    }

    public function test_the_list_asks_for_a_recent_reauthentication_and_comes_back_to_the_page(): void
    {
        $this->holding(PermissionKey::AccessAccessRecordView, PermissionKey::AccessToolSessionView);
        $this->api->respond('GET', self::PATH, 403, self::reauthenticationNeeded());
        $this->reauthenticationAddressAnswered();

        $this->get('/admin/accessRecords?allowed=no')->assertStatus(403)->assertSee('data-testid="confirmDialog"', false)->assertSee('action="/confirm"', false);
        $body = $this->onlyCallTo('POST', '/api/v1/frontendReauthentications')['body'];
        $this->assertIsArray($body);
        $this->assertSame(['listAccessRecords', []], [$body['operationId'], $body['pathParameters']]);
        $state = $this->askedState();

        $this->confirmThePage()->assertRedirect('/admin/accessRecords?allowed=no');
        $this->api->respond('GET', self::PATH, 200, ['items' => [self::record('RecordId00000000000001', '-5 minutes')], 'previousCursor' => null, 'nextCursor' => null]);
        $this->get('/admin/accessRecords?allowed=no')->assertOk()->assertSee('Bench reader')->assertDontSee('data-testid="confirmDialog"', false);
        $this->post('/confirm', [Reauthentications::STATE_FIELD => $state])->assertStatus(409);
    }

    public function test_a_refused_list_is_shown_above_the_checks_in_the_api_words_under_the_bar(): void
    {
        $this->holding(PermissionKey::AccessAccessRecordView, PermissionKey::AccessToolSessionView);
        $this->api->respond('GET', self::PATH, 403, self::refusal('permissionMissing', 'You may not see the access record.'));

        $html = (string) $this->get('/admin/accessRecords?reason=outOfService')->assertForbidden()->getContent();

        $this->assertLessThan(strpos($html, 'You may not see the access record.'), strpos($html, 'data-testid="listBar"'), 'The bar stays above, to change the filter.');
        $this->assertLessThan(strpos($html, 'You may not see the access record.'), strpos($html, 'data-testid="accessRecords"'));
        $this->assertStringNotContainsString('data-testid="noAccessRecords"', $html);
    }

    public function test_the_menu_offers_the_page_only_to_a_person_who_may_read_it(): void
    {
        $this->holding(PermissionKey::AccessToolView);
        $this->api->always('GET', '/api/v1/tools', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $response = $this->get('/admin/tools');

        self::assertMenuOffers($response, 'Tools', true);
        self::assertMenuOffers($response, 'Access record', false);
    }

    /**
     * A check as the API answers it.
     *
     * @param  string  $id  Its id.
     * @param  string  $ago  When it was answered, from the test's moment.
     * @param  bool  $allowed  Whether it allowed.
     * @param  ?string  $reason  Why it refused; null where it allowed.
     * @param  ?array<string, string>  $person  The person, or null.
     * @param  ?array<string, string>  $tool  The tool, or null.
     * @param  ?array<string, string>  $area  The area, or null.
     * @param  ?array<string, string>  $hardware  The hardware, or null.
     * @param  ?string  $credentialType  The type of credential, or null.
     * @param  string  $action  `start`, `ask` or `unlock`.
     * @param  bool  $agreementsNotAsked  Whether it let in a member the agreements were not asked of.
     * @return array<string, mixed>
     */
    private static function record(
        string $id,
        string $ago,
        bool $allowed = true,
        ?string $reason = null,
        ?array $person = ['id' => self::PERSON, 'etag' => '"r059a5252f6c78a5eaf10c09f9f11ab7f"', 'name' => 'Sample Member'],
        ?array $tool = ['id' => self::TOOL, 'etag' => '"r3425f836645bf8f5cd84b704b2b4a1e5"', 'name' => 'Laser engraver'],
        ?array $area = ['id' => self::AREA, 'etag' => '"r2840c4896378d0114b6cdcb2347bcd5d"', 'name' => 'Wood shop'],
        ?array $hardware = ['id' => self::HARDWARE, 'etag' => '"r370221b508d4146b22ae1f75d8ec773b"', 'name' => 'Bench reader'],
        ?string $credentialType = 'badge',
        string $action = 'start',
        bool $agreementsNotAsked = false,
    ): array {
        return [
            'id' => $id,
            'etag' => '"r0bd6f71fd676b9ac112fd94eaade2c60"',
            'checkedAt' => self::at($ago),
            'action' => $action,
            'allowed' => $allowed,
            'reason' => $reason,
            'agreementsNotAsked' => $agreementsNotAsked,
            'credentialType' => $credentialType,
            'person' => $person,
            'tool' => $tool,
            'area' => $area,
            'hardware' => $hardware,
            'registrationId' => null,
            'ruleRefusal' => null,
            'session' => null,
            'unlockedUntil' => null,
            'unlockedBy' => null,
            'unlockedByIntegrationKey' => null,
        ];
    }

    /**
     * The markup of one row of the table, by its record's id.
     *
     * @param  string  $html  The page.
     * @param  string  $id  The record's id.
     */
    private function rowOf(string $html, string $id): string
    {
        $found = preg_match('#<tr data-testid="accessRecord" data-id="'.$id.'">(.*?)</tr>#s', $html, $match);
        $this->assertSame(1, $found, 'The row is drawn.');

        return $match[1];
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
