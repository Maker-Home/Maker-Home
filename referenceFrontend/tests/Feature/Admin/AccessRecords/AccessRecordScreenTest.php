<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\AccessRecords;

use App\ApiClient\PermissionKey;
use App\Services\Admin\Reauthentications;
use Carbon\CarbonImmutable;
use Tests\Feature\Admin\IntegrationScreenTestCase;

/**
 * The access record's screen (docs/design.md ACC-13, SEC-8, SEC-59): the checks listed newest first as
 * the API answers them, each filter sent as the operation takes it, one page read for each page drawn,
 * the reauthentication the read asks for, a person, tool, area or hardware the API gave as null not
 * shown, each refusal in the API's words, and the menu entry offered only to a person who may read it.
 */
final class AccessRecordScreenTest extends IntegrationScreenTestCase
{
    private const string PATH = '/api/v1/accessRecords';

    private const string PERSON = 'SamplePersonId00000001';

    private const string TOOL = 'SampleToolId0000000001';

    private const string AREA = 'SampleAreaId0000000001';

    private const string HARDWARE = 'SampleHardwareId000001';

    public function test_the_checks_are_listed_with_their_words_and_paged_on(): void
    {
        $this->holding(PermissionKey::AccessRecordView);
        $this->api->answer('GET', self::PATH, 200, ['items' => [
            self::record('RecordId00000000000001', '-5 minutes', allowed: false, reason: 'membershipLapsed'),
            self::record('RecordId00000000000002', '-1 hour', tool: null),
        ], 'nextCursor' => 'nextRecords']);

        $response = $this->get('/admin/accessRecords');

        $response->assertOk();
        self::assertAnAdminPage($response);
        self::assertMenuOffers($response, 'Access record', true);
        $response->assertSeeInOrder(['>Time</th>', '>Person</th>', '>Place</th>', '>Result</th>', '>Reason</th>', '>Credential</th>', '>Hardware</th>'], false);
        $response->assertSeeInOrder([self::shown('-5 minutes'), 'Sample Member', 'Laser cutter', 'Refused', 'Membership lapsed', 'Badge', 'Bench reader']);
        $response->assertSeeInOrder([self::shown('-1 hour'), 'Sample Member', 'Wood shop', 'Allowed', '—', 'Badge', 'Bench reader']);
        $response->assertSee('href="http://localhost/admin/accessRecords?personId='.self::PERSON.'"', false);
        $response->assertSee('href="http://localhost/admin/accessRecords?toolId='.self::TOOL.'"', false);
        $response->assertSee('href="http://localhost/admin/accessRecords?areaId='.self::AREA.'"', false);
        $response->assertSee('href="http://localhost/admin/accessRecords?hardwareId='.self::HARDWARE.'"', false);
        $response->assertSee('href="http://localhost/admin/accessRecords?cursor=nextRecords"', false);
        $this->assertStringNotContainsString('membershipLapsed', $this->rowOf((string) $response->getContent(), 'RecordId00000000000001'), 'A reason is shown in words, never as its value.');
        $this->assertSame([], $this->onlyCallTo('GET', self::PATH)['query'], 'One page of the list is read, with no filter.');
        $called = array_values(array_unique(array_map(static fn (array $call): string => $call['method'].' '.$call['path'], $this->api->calls)));
        sort($called);
        $this->assertSame(['GET /api/v1/accessRecords', 'GET /api/v1/organization', 'GET /api/v1/tokens/current'], $called, 'The page asks for the list and for its frame alone.');
    }

    public function test_each_filter_is_sent_as_the_operation_takes_it_and_kept_on_the_next_page(): void
    {
        $this->holding(PermissionKey::AccessRecordView);
        $this->api->answer('GET', self::PATH, 200, ['items' => [self::record('RecordId00000000000001', '-5 minutes', allowed: false, reason: 'outOfService')], 'nextCursor' => 'nextRecords']);
        $from = CarbonImmutable::now()->subDay()->setTimezone(self::ZONE);
        $before = CarbonImmutable::now()->setTimezone(self::ZONE);
        $query = [
            'personId' => self::PERSON,
            'toolId' => self::TOOL,
            'areaId' => self::AREA,
            'hardwareId' => self::HARDWARE,
            'allowed' => 'false',
            'reason' => 'outOfService',
            'checkedAtFrom' => $from->format('Y-m-d\TH:i'),
            'checkedAtBefore' => $before->format('Y-m-d\TH:i'),
        ];

        $response = $this->get('/admin/accessRecords?'.http_build_query($query));

        $response->assertOk();
        $this->assertSame([
            'personId' => self::PERSON,
            'toolId' => self::TOOL,
            'areaId' => self::AREA,
            'hardwareId' => self::HARDWARE,
            'allowed' => 'false',
            'reason' => 'outOfService',
            'checkedAtFrom' => self::at('-1 day'),
            'checkedAtBefore' => self::at('+0 minutes'),
        ], $this->onlyCallTo('GET', self::PATH)['query']);
        foreach (['personId', 'toolId', 'areaId', 'hardwareId'] as $setByLink) {
            $response->assertSee('name="'.$setByLink.'" value="'.$query[$setByLink].'"', false);
        }
        $response->assertSee('<option value="outOfService" selected>Out of service</option>', false);
        $response->assertSee('href="http://localhost/admin/accessRecords?'.htmlspecialchars(http_build_query([...$query, 'cursor' => 'nextRecords'])).'"', false);
    }

    public function test_the_result_filter_asks_for_the_checks_that_allowed(): void
    {
        $this->holding(PermissionKey::AccessRecordView);
        $this->api->answer('GET', self::PATH, 200, ['items' => [], 'nextCursor' => null]);

        $response = $this->get('/admin/accessRecords?allowed=true');

        $response->assertOk()->assertSee('No scans found.')->assertSee('Show all scans');
        $this->assertSame(['allowed' => 'true'], $this->onlyCallTo('GET', self::PATH)['query']);
    }

    public function test_the_person_tool_area_and_hardware_fields_are_drawn_only_while_set(): void
    {
        $this->holding(PermissionKey::AccessRecordView);
        $this->api->answer('GET', self::PATH, 200, ['items' => [], 'nextCursor' => null]);

        $response = $this->get('/admin/accessRecords');

        foreach (['personId', 'toolId', 'areaId', 'hardwareId'] as $setByLink) {
            $response->assertDontSee('name="'.$setByLink.'"', false);
        }
        foreach (['checkedAtFrom', 'checkedAtBefore', 'allowed', 'reason'] as $always) {
            $response->assertSee('name="'.$always.'"', false);
        }
        $response->assertDontSee('Show all scans');
    }

    public function test_a_time_that_is_not_one_is_refused_without_asking_the_api(): void
    {
        $this->holding(PermissionKey::AccessRecordView);

        $response = $this->get('/admin/accessRecords?checkedAtFrom=yesterday');

        $response->assertStatus(400)->assertSee('This is not a date and time.')->assertSee('aria-invalid="true"', false);
        $this->assertSame([], $this->api->callsTo('GET', self::PATH));
    }

    public function test_a_row_draws_no_person_place_credential_or_hardware_the_api_did_not_give(): void
    {
        $this->holding(PermissionKey::AccessRecordView);
        $this->api->answer('GET', self::PATH, 200, ['items' => [
            self::record('RecordId00000000000003', '-2 minutes', allowed: false, reason: 'credentialUnknown', person: null, tool: null, area: null, hardware: null, credentialType: null),
        ], 'nextCursor' => null]);

        $response = $this->get('/admin/accessRecords');

        $response->assertOk();
        $row = $this->rowOf((string) $response->getContent(), 'RecordId00000000000003');
        $this->assertStringContainsString('Unknown credential', $row);
        $this->assertStringContainsString('Refused', $row);
        foreach (['Sample Member', 'Laser cutter', 'Wood shop', 'Bench reader', 'Badge', 'href='] as $absent) {
            $this->assertStringNotContainsString($absent, $row, 'Nothing the API gave as null is drawn.');
        }
        $this->assertSame(3, substr_count($row, '<span class="text-secondary">—</span>'), 'The person, the place and the hardware are each a dash.');
    }

    public function test_the_list_asks_for_a_recent_reauthentication_and_comes_back_to_the_page(): void
    {
        $this->holding(PermissionKey::AccessRecordView);
        $this->api->answer('GET', self::PATH, 403, self::reauthenticationNeeded());
        $this->reauthenticationAddressAnswered();

        $this->get('/admin/accessRecords?allowed=false')->assertStatus(403)->assertSee('data-testid="confirmDialog"', false)->assertSee('action="/confirm"', false);
        $body = $this->onlyCallTo('POST', '/api/v1/frontendReauthentications')['body'];
        $this->assertIsArray($body);
        $this->assertSame(['listAccessRecords', []], [$body['operationId'], $body['pathParameters']]);
        $state = $this->askedState();

        $this->confirmThePage()->assertRedirect('/admin/accessRecords?allowed=false');
        $this->api->answer('GET', self::PATH, 200, ['items' => [self::record('RecordId00000000000001', '-5 minutes')], 'nextCursor' => null]);
        $this->get('/admin/accessRecords?allowed=false')->assertOk()->assertSee('Bench reader')->assertDontSee('data-testid="confirmDialog"', false);
        $this->post('/confirm', [Reauthentications::STATE_FIELD => $state])->assertStatus(409);
    }

    public function test_a_refused_list_is_shown_in_the_api_words(): void
    {
        $this->holding(PermissionKey::AccessRecordView);
        $this->api->answer('GET', self::PATH, 403, self::refusal('permissionMissing', 'You may not see the access record.'));

        $response = $this->get('/admin/accessRecords');

        $response->assertForbidden()->assertSee('You may not see the access record.');
    }

    public function test_the_menu_offers_the_page_only_to_a_person_who_may_read_it(): void
    {
        $this->holding(PermissionKey::AccessToolView);
        $this->api->always('GET', '/api/v1/tools', 200, ['items' => [], 'nextCursor' => null]);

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
     * @return array<string, mixed>
     */
    private static function record(
        string $id,
        string $ago,
        bool $allowed = true,
        ?string $reason = null,
        ?array $person = ['id' => self::PERSON, 'name' => 'Sample Member'],
        ?array $tool = ['id' => self::TOOL, 'name' => 'Laser cutter'],
        ?array $area = ['id' => self::AREA, 'name' => 'Wood shop'],
        ?array $hardware = ['id' => self::HARDWARE, 'name' => 'Bench reader'],
        ?string $credentialType = 'badge',
    ): array {
        return [
            'id' => $id,
            'checkedAt' => self::at($ago),
            'allowed' => $allowed,
            'reason' => $reason,
            'credentialType' => $credentialType,
            'person' => $person,
            'tool' => $tool,
            'area' => $area,
            'hardware' => $hardware,
            'eventRegistrationId' => null,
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
}
