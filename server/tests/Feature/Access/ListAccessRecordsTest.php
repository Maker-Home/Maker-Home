<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Contracts\ActorContext;
use App\Contracts\Permissions\LimitedReach;
use App\Enums\Access\AccessAction;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Access\ListAccessRecordsRequest;
use App\Http\Requests\Audit\ListAuditEntriesRequest;
use App\Models\Access\AccessRecord;
use App\Models\People\Person;
use Carbon\CarbonImmutable;
use Database\Fixtures\MembershipFixture;
use Database\Fixtures\PersonFixture;
use Database\Fixtures\SignedAgreementFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Areas\AreasTestCase;
use Tests\Support\Access\WithheldReach;
use Tests\Support\Badges\BadgeCodes;
use Tests\Support\Badges\PhoneKey;
use Tests\Support\FakeActorContext;
use Tests\Support\Lists\OrganizationDays;

/**
 * Reading the access record (docs/design.md ACC-13, SEC-8, AUD-2, PRM-5, R608): every check made with
 * start, newest first, with what it names and never what was scanned; each filter keeps the matching
 * checks alone, and one that names nothing the caller may see keeps none; each check says whether it let in
 * a member the agreements were not asked of (MIG-24), and a filter keeps those or the others; an area's steward is given the
 * checks of their area, of every area inside it and of the tools there, and no other, a check at a tool
 * belonging to the area the tool is in now; the operation asks
 * the permission and a recent reauthentication; each person a page names to another caller is recorded
 * as read.
 */
final class ListAccessRecordsTest extends AreasTestCase
{
    /** Each person's badge, a phone enrolled for them at their first code. */
    private ?BadgeCodes $badges = null;

    public function test_an_admin_lists_every_check_newest_first_with_what_it_names_and_never_what_was_scanned(): void
    {
        $admin = $this->recordReader();
        $areaId = $this->area($admin['headers']);
        $toolId = $this->tool($admin['headers'], $areaId);
        $atTool = $this->reader($admin['headers']);
        $atArea = $this->reader($admin['headers']);
        $this->locate($admin['headers'], $atTool['id'], 'tool', $toolId)->assertStatus(200);
        $this->locate($admin['headers'], $atArea['id'], 'area', $areaId)->assertStatus(200);
        $person = $this->member();
        $code = $this->badgeOf($person);
        $unknown = $this->unknownCode();
        $this->scan($code, $atTool['key']);
        $this->scan($unknown, $atArea['key']);

        $response = $this->list('areaId='.$areaId, $admin['headers']);
        $this->assertAnswersAsDeclared($response);
        $items = $response->json('items');
        $this->assertIsArray($items);
        $this->assertCount(2, $items);
        [$refused, $allowed] = $items;
        $this->assertSame([false, 'credentialUnknown', null, null, null], [$refused['allowed'], $refused['reason'], $refused['credentialType'], $refused['person'], $refused['tool']]);
        $this->assertSame([$areaId, $atArea['id']], [$refused['area']['id'], $refused['hardware']['id']]);
        $this->assertSame([true, null, 'badge', $person->public_id, $person->display_name], [$allowed['allowed'], $allowed['reason'], $allowed['credentialType'], $allowed['person']['id'], $allowed['person']['name']]);
        $this->assertSame([$toolId, null, $atTool['id']], [$allowed['tool']['id'], $allowed['area'], $allowed['hardware']['id']]);
        $this->assertGreaterThanOrEqual($allowed['checkedAt'], $refused['checkedAt'], 'Newest first.');
        $this->assertNull($response->json('nextCursor'));
        $this->assertStringNotContainsString($code, (string) $response->getContent(), 'What was scanned is in no answer.');
        $this->assertStringNotContainsString($unknown, (string) $response->getContent());

        $first = $this->list('areaId='.$areaId.'&limit=1', $admin['headers']);
        $this->assertSame([$refused['id']], $this->ids($first));
        $cursor = $first->json('nextCursor');
        $this->assertIsString($cursor);
        $this->assertSame([$allowed['id']], $this->ids($this->list('areaId='.$areaId.'&limit=1&cursor='.urlencode($cursor), $admin['headers'])));
    }

    public function test_each_filter_keeps_the_matching_checks_alone_and_one_that_names_nothing_keeps_none(): void
    {
        $admin = $this->recordReader();
        [$top, $inside] = $this->chain($admin['headers'], 2);
        $toolId = $this->tool($admin['headers'], $inside);
        $atTool = $this->reader($admin['headers']);
        $atTop = $this->reader($admin['headers']);
        $this->locate($admin['headers'], $atTool['id'], 'tool', $toolId)->assertStatus(200);
        $this->locate($admin['headers'], $atTop['id'], 'area', $top)->assertStatus(200);
        $person = $this->member();
        $code = $this->badgeOf($person);
        $other = $this->member();
        $this->scan($code, $atTool['key']);
        $this->travel(2)->minutes();
        $this->scan($this->badgeOf($other), $atTop['key']);
        $this->travel(2)->minutes();
        $this->scan($this->unknownCode(), $atTop['key']);
        $whole = $this->list('areaId='.$top, $admin['headers']);
        $all = $this->ids($whole);
        $this->assertCount(3, $all, 'The area above takes in the tool of the area inside it.');
        [$thirdId, $secondId, $firstId] = $all;
        $second = (string) $whole->json('items.1.checkedAt');

        $as = $admin['headers'];
        $this->assertSame([$firstId], $this->ids($this->list('personId='.$person->public_id, $as)));
        $this->assertSame([$firstId], $this->ids($this->list('toolId='.$toolId, $as)));
        $this->assertSame([$firstId], $this->ids($this->list('areaId='.$inside, $as)));
        $this->assertSame([$thirdId, $secondId], $this->ids($this->list('hardwareId='.$atTop['id'], $as)));
        $this->assertSame([$secondId, $firstId], $this->ids($this->list('areaId='.$top.'&allowed=true', $as)));
        $this->assertSame([$thirdId], $this->ids($this->list('areaId='.$top.'&allowed=false', $as)));
        $this->assertSame([$thirdId], $this->ids($this->list('areaId='.$top.'&reason=credentialUnknown', $as)));
        $this->assertSame([], $this->ids($this->list('areaId='.$top.'&reason=suspended', $as)));
        $this->assertSame([$thirdId, $secondId], $this->ids($this->list('areaId='.$top.'&checkedAtFrom='.urlencode($second), $as)));
        $this->assertSame([$firstId], $this->ids($this->list('areaId='.$top.'&checkedAtBefore='.urlencode($second), $as)));

        foreach (['personId', 'toolId', 'areaId', 'hardwareId'] as $field) {
            $this->assertSame([], $this->ids($this->list($field.'='.$this->ids->next()->value, $as)), $field.' that names nothing keeps nothing.');
        }
        $this->list('reason=', $as)->assertStatus(400);
        $this->list('scanned='.$code, $as)->assertStatus(400);
        $this->list('allowed=perhaps', $as)->assertStatus(400);
    }

    public function test_each_check_says_whether_the_agreements_were_not_asked_and_the_filter_keeps_those_or_the_others(): void
    {
        $admin = $this->recordReader();
        $areaId = $this->area($admin['headers']);
        $reader = $this->readerAt($admin['headers'], 'area', $areaId);
        $this->scan($this->badgeOf($this->member()), $reader['key']);
        $imported = $this->member();
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person());
        DB::transaction(fn (): bool => (new AccessRecord([
            'action' => AccessAction::Start,
            'person_id' => $imported->id,
            'credential_type' => AccessCredentialType::Badge,
            'allowed' => true,
            'reason' => null,
            'checked_at' => CarbonImmutable::now()->addMinute()->utc(),
            'area_id' => (int) DB::table('areas')->where('public_id', $areaId)->value('id'),
            'agreements_not_asked' => true,
        ]))->save());
        $as = $admin['headers'];

        $whole = $this->list('areaId='.$areaId, $as);
        $this->assertAnswersAsDeclared($whole);
        [$notAsked, $asked] = (array) $whole->json('items');
        $this->assertSame([true, $imported->public_id, false], [$notAsked['agreementsNotAsked'], $notAsked['person']['id'], $asked['agreementsNotAsked']]);
        $this->assertSame([$notAsked['id']], $this->ids($this->list('areaId='.$areaId.'&agreementsNotAsked=true', $as)));
        $this->assertSame([$asked['id']], $this->ids($this->list('areaId='.$areaId.'&agreementsNotAsked=false', $as)));
        $this->list('agreementsNotAsked=perhaps', $as)->assertStatus(400);
    }

    public function test_a_steward_lists_their_area_everything_inside_it_and_its_tools_and_nothing_else(): void
    {
        $admin = $this->recordReader();
        [$building, $own, $room] = $this->chain($admin['headers'], 3);
        $sibling = $this->area($admin['headers'], $building);
        $roomTool = $this->tool($admin['headers'], $room);
        $siblingTool = $this->tool($admin['headers'], $sibling);
        $loneTool = $this->tool($admin['headers']);
        $readers = [
            'room tool' => $this->readerAt($admin['headers'], 'tool', $roomTool),
            'own' => $this->readerAt($admin['headers'], 'area', $own),
            'sibling tool' => $this->readerAt($admin['headers'], 'tool', $siblingTool),
            'building' => $this->readerAt($admin['headers'], 'area', $building),
            'lone tool' => $this->readerAt($admin['headers'], 'tool', $loneTool),
            'nowhere' => $this->reader($admin['headers']),
        ];
        $person = $this->member();
        foreach ($readers as $reader) {
            $this->scan($this->badgeOf($person), $reader['key']);
        }
        $steward = $this->steward($own);

        $response = $this->list('', $steward['headers']);
        $this->assertAnswersAsDeclared($response);
        $items = $response->json('items');
        $this->assertIsArray($items);
        $this->assertSame([$readers['own']['id'], $readers['room tool']['id']], array_map(static fn (array $item): string => (string) $item['hardware']['id'], $items));
        $this->assertSame([$own, $roomTool], [$items[0]['area']['id'], $items[1]['tool']['id']]);
        $this->assertSame([$person->public_id, $person->public_id], [$items[0]['person']['id'], $items[1]['person']['id']], 'The person an entry mentions is named to a steward who may not read people.');

        foreach (['areaId' => $sibling, 'toolId' => $loneTool, 'hardwareId' => $readers['building']['id']] as $field => $id) {
            $hidden = $this->list($field.'='.$id, $steward['headers']);
            $this->assertSame([], $this->ids($hidden), "A {$field} beyond the steward's limit keeps nothing.");
            $this->assertSame($hidden->json('items'), $this->list($field.'='.$this->ids->next()->value, $steward['headers'])->assertStatus(200)->json('items'), "A {$field} beyond the limit is answered as one that names nothing.");
        }
        $this->assertCount(1, $this->ids($this->list('toolId='.$roomTool, $steward['headers'])), 'A tool of their own area is filtered by.');
        $this->assertSame([], $this->ids($this->list('areaId='.$building, $steward['headers'])), 'An area above their own keeps nothing.');
        $this->assertCount(2, $this->ids($this->list('areaId='.$own, $steward['headers'])), 'Their own area is filtered by, and no wider than the limit.');
        $this->assertCount(2, $this->ids($this->list('personId='.$person->public_id, $steward['headers'])), 'A filter on a person narrows the entries the steward reads.');
        $this->assertCount(6, $this->ids($this->list('personId='.$person->public_id, $admin['headers'])));
    }

    public function test_a_steward_pages_their_area_and_its_tools_whole_under_each_filter_alone_and_two_together(): void
    {
        $admin = $this->recordReader();
        [$building, $own, $room] = $this->chain($admin['headers'], 3);
        $roomTool = $this->tool($admin['headers'], $room);
        $siblingTool = $this->tool($admin['headers'], $this->area($admin['headers'], $building));
        $readers = [
            'own' => $this->readerAt($admin['headers'], 'area', $own),
            'room tool' => $this->readerAt($admin['headers'], 'tool', $roomTool),
            'sibling tool' => $this->readerAt($admin['headers'], 'tool', $siblingTool),
            'building' => $this->readerAt($admin['headers'], 'area', $building),
            'nowhere' => $this->reader($admin['headers']),
        ];
        $person = $this->member();
        foreach ($readers as $reader) {
            $this->scan($this->badgeOf($person), $reader['key']);
            $this->scan($this->unknownCode(), $reader['key']);
        }
        $steward = $this->steward($own);
        $stewards = [$readers['own']['id'], $readers['room tool']['id']];

        foreach (['', 'allowed=true', 'allowed=false', 'reason=credentialUnknown', 'action=start', 'areaId='.$own, 'toolId='.$roomTool, 'areaId='.$own.'&allowed=false', 'toolId='.$roomTool.'&allowed=true', 'allowed=false&reason=credentialUnknown'] as $query) {
            // The admin's list is kept to each of the steward's readers, since the run's database holds every check the other tests left.
            $expected = [];
            foreach ($stewards as $hardwareId) {
                $expected = [...$expected, ...array_keys($this->walked(ltrim($query.'&hardwareId='.$hardwareId, '&'), $admin['headers']))];
            }
            $this->assertNotSame([], $expected, "The steward's area has checks under '{$query}'.");
            $this->assertEqualsCanonicalizing($expected, array_keys($this->walked($query, $steward['headers'])), "Under '{$query}' the steward is given their area's checks and its tools', every page full, and no other.");
        }
        foreach (['', 'allowed=false'] as $query) {
            $this->assertCount(count(array_keys($this->walked($query, $steward['headers']))), $this->walkedWithTotal('/api/v1/accessRecords?'.$query, $steward['headers'], 2), "The steward is told how many checks of theirs there are under '{$query}', and none of another area.");
        }
    }

    public function test_a_check_at_a_tool_moved_to_another_area_is_given_to_the_new_area_s_steward_and_no_longer_to_the_old_area_s(): void
    {
        $admin = $this->recordReader();
        $building = $this->area($admin['headers']);
        $old = $this->area($admin['headers'], $building);
        $new = $this->area($admin['headers'], $building);
        $tool = $this->tool($admin['headers'], $old);
        $reader = $this->readerAt($admin['headers'], 'tool', $tool);
        $this->scan($this->badgeOf($this->member()), $reader['key']);
        $check = $this->ids($this->list('hardwareId='.$reader['id'], $admin['headers']));
        $this->assertCount(1, $check);
        $oldSteward = $this->steward($old);
        $newSteward = $this->steward($new);
        $this->assertSame($check, $this->ids($this->list('', $oldSteward['headers'])), 'Before the move, the old area\'s steward is given the check at its tool.');
        $this->assertSame([], $this->ids($this->list('', $newSteward['headers'])));

        $this->callOperationFromRead('PATCH', '/api/v1/tools/'.$tool, ['areaId' => $new], $admin['headers'])->assertStatus(200);

        $this->assertSame([], $this->ids($this->list('', $oldSteward['headers'])), 'A check belongs to its tool\'s area now: the old area\'s steward is no longer given it.');
        $this->assertSame($check, $this->ids($this->list('', $newSteward['headers'])), 'The new area\'s steward is given it.');
    }

    public function test_it_asks_the_permission_and_a_recent_reauthentication_of_a_person_and_of_a_key_alike(): void
    {
        $admin = $this->recordReader();
        $viewer = $this->admin(self::everyPermissionOf([Area::Members]));
        $this->list('', $viewer['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'access.accessRecord.view');
        $maker = $this->admin([...self::everyPermissionOf([Area::Access, Area::System]), Permission::ReportsReportRunExportPersonalData]);
        $key = $this->makeKey($maker['headers'], ['access.accessRecord.view', 'access.toolSession.view'], ['expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\\TH:i:s\\Z')]);

        $this->list('', $admin['headers'])->assertStatus(200);
        $this->reauthentications->given = false;
        $this->list('', $admin['headers'])->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
    }

    public function test_each_person_a_page_names_to_another_caller_is_recorded_as_read_and_the_caller_is_not(): void
    {
        $admin = $this->recordReader();
        $reader = $this->reader($admin['headers']);
        $person = $this->member();
        $code = $this->badgeOf($person);
        $this->scan($code, $reader['key']);
        $this->scan($this->badgeOf($person), $reader['key']);
        $own = $this->badgeOf($admin['person']);
        $this->scan($own, $reader['key']);
        $before = $this->readsOf($person);
        $ownBefore = $this->readsOf($admin['person']);

        $items = $this->ids($this->list('hardwareId='.$reader['id'], $admin['headers']));
        $this->assertCount(3, $items);
        $this->assertSame($before + 1, $this->readsOf($person), 'One read a person, however many checks name them.');
        $this->assertSame($ownBefore, $this->readsOf($admin['person']), 'The caller reading their own checks is not recorded.');
        $this->list('hardwareId='.$this->ids->next()->value, $admin['headers'])->assertStatus(200);
        $this->assertSame($before + 1, $this->readsOf($person), 'A page that names nobody records nothing.');
    }

    public function test_a_preset_lists_the_checks_its_two_moments_list(): void
    {
        $now = CarbonImmutable::now();
        $this->travelTo($now->subDays(2));
        $admin = $this->recordReader();
        [$top] = $this->chain($admin['headers'], 1);
        $reader = $this->readerAt($admin['headers'], 'area', $top);
        $holder = $this->member();
        $code = $this->badgeOf($holder);
        $this->scan($code, $reader['key']);
        $this->travelTo($now);
        $this->scan($this->badgeOf($holder), $reader['key']);
        $as = $this->recordReader()['headers'];
        $days = $this->app->make(OrganizationDays::class);

        $today = $this->ids($this->list('areaId='.$top.'&checkedAtPreset=today', $as));
        $this->assertCount(1, $today);
        $this->assertSame($this->ids($this->list('areaId='.$top.'&'.$days->moments('checkedAtFrom', 'checkedAtBefore', 0, 0), $as)), $today);
        $this->assertCount(2, $this->ids($this->list('areaId='.$top.'&checkedAtPreset=last7Days', $as)));
    }

    public function test_a_look_up_of_one_person_is_recorded_as_read_even_where_it_finds_nothing(): void
    {
        $admin = $this->recordReader();
        $person = $this->member();
        $before = $this->readsOf($person);
        $ownBefore = $this->readsOf($admin['person']);
        $from = now()->utc()->subDays(2)->format('Y-m-d\\TH:i:s\\Z');
        $until = now()->utc()->subDay()->format('Y-m-d\\TH:i:s\\Z');

        $this->assertSame([], $this->ids($this->list('personId='.$person->public_id.'&checkedAtFrom='.$from.'&checkedAtBefore='.$until, $admin['headers'])));
        $this->assertSame($before + 1, $this->readsOf($person), 'The look-up is the act.');
        $this->list('personId='.$admin['person']->public_id, $admin['headers'])->assertStatus(200);
        $this->assertSame($ownBefore, $this->readsOf($admin['person']), 'Looking up oneself is not recorded.');
        $steward = $this->admin(self::everyPermissionOf([Area::Access]));
        $this->list('personId='.$person->public_id, $steward['headers'])->assertStatus(200);
        $this->assertSame($before + 2, $this->readsOf($person), 'A filter on a person narrows the entries a caller who may not read people reads, and the look-up is recorded as for anyone.');
    }

    public function test_the_place_and_the_hardware_are_named_to_a_caller_who_may_not_read_them(): void
    {
        $admin = $this->recordReader();
        $areaId = $this->area($admin['headers']);
        $toolId = $this->tool($admin['headers'], $areaId);
        $atTool = $this->readerAt($admin['headers'], 'tool', $toolId);
        $atArea = $this->readerAt($admin['headers'], 'area', $areaId);
        $person = $this->member();
        $code = $this->badgeOf($person);
        $this->scan($code, $atTool['key']);
        $this->scan($this->badgeOf($person), $atArea['key']);
        // The levels give the three with the record's own, so the caller who holds the record's alone is made here.
        $this->app->instance(LimitedReach::class, new WithheldReach($this->app->make(LimitedReach::class), [Permission::AccessToolView, Permission::AccessAreaView, Permission::AccessHardwareView, Permission::AccessHardwareReleaseView]));

        $held = $this->list('personId='.$person->public_id, $admin['headers'])->json('items');
        // Held within limits that reach none of them, a filter by one keeps nothing; held nowhere, it is refused (ListFilterRefusalsTest).
        foreach (['areaId' => $areaId, 'toolId' => $toolId, 'hardwareId' => $atTool['id']] as $field => $id) {
            $this->assertSame([], $this->ids($this->list($field.'='.$id, $admin['headers'])), "A {$field} the caller does not reach keeps nothing.");
        }

        $this->assertIsArray($held);
        $this->assertCount(2, $held, 'The record\'s own permission is held for every record.');
        foreach ($held as $item) {
            // A mention is a reference given with the entry, whoever may read the record it names.
            $this->assertNotNull($item['tool'] ?? $item['area'], 'The tool or the area is named without access.tool.view or access.area.view.');
            $this->assertNotNull($item['hardware'], 'The hardware is named without access.hardware.view.');
            $this->assertNotNull($item['person']);
        }
    }

    public function test_the_audit_trail_shows_nobody_who_came_in_or_where(): void
    {
        $admin = $this->recordReader();
        $areaId = $this->area($admin['headers']);
        $atArea = $this->readerAt($admin['headers'], 'area', $areaId);
        $person = $this->member();
        $code = $this->badgeOf($person);
        $this->scan($code, $atArea['key']);
        $record = $this->stored(AccessRecord::class)->where('person_id', $person->id)->sole();
        $this->assertInstanceOf(AccessRecord::class, $record);
        $auditor = $this->admin(self::everyPermissionOf([Area::System]));
        $everything = $this->admin(self::everyPermissionOf([Area::System, Area::Access, Area::Members]));

        foreach (['an auditor alone' => $auditor, 'an admin who may read the access record' => $everything] as $who => $caller) {
            $response = $this->callOperation('GET', '/api/v1/auditEntries?recordType=accessRecord&recordId='.$record->public_id, headers: $caller['headers'])->assertStatus(200);
            $changes = array_column((array) $response->json('items.0.changes'), null, 'field');
            foreach (['personId', 'areaId', 'toolId', 'classPassId'] as $field) {
                $this->assertSame(['sensitive', null, null], [$changes[$field]['auditClass'] ?? null, $changes[$field]['before'] ?? null, $changes[$field]['after'] ?? null], "{$field} to {$who}.");
            }
            $this->assertSame(true, $changes['allowed']['after'] ?? null, 'The answer is ordinary.');
            $this->assertStringNotContainsString($person->public_id, (string) $response->getContent(), "Nobody is named to {$who}.");
            $this->assertStringNotContainsString($areaId, (string) $response->getContent());
            $about = $this->callOperation('GET', '/api/v1/auditEntries?aboutPersonId='.$person->public_id, headers: $caller['headers'])->assertStatus(200);
            $this->assertNotContains('accessRecord', array_column(array_column((array) $about->json('items'), 'record'), 'type'), "Nor found by the person, to {$who}.");
        }
    }

    /**
     * Call an operation, as the base class does, forgetting this operation's form request after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        $this->app->forgetInstance(ListAccessRecordsRequest::class);
        $this->app->forgetInstance(ListAuditEntriesRequest::class);

        return $response;
    }

    /**
     * An admin who manages access and may see people's names.
     *
     * @return array{personId: string, headers: array<string, string>, person: Person}
     */
    private function recordReader(): array
    {
        $admin = $this->admin([...self::everyPermissionOf([Area::Access]), Permission::MembersPersonView]);

        return ['personId' => $admin['personId'], 'headers' => $admin['headers'], 'person' => $admin['person']];
    }

    /**
     * A reader added, set up and located at a tool or an area through the operations.
     *
     * @param  array<string, string>  $as  The admin's headers.
     * @param  string  $type  `tool` or `area`.
     * @param  string  $placeId  The place.
     * @return array{id: string, key: string}
     */
    private function readerAt(array $as, string $type, string $placeId): array
    {
        $reader = $this->reader($as);
        $this->locate($as, $reader['id'], $type, $placeId)->assertStatus(200);

        return $reader;
    }

    /**
     * A member in good standing, current in the agreement.
     */
    private function member(): Person
    {
        $person = $this->app->make(PersonFixture::class)->person();
        $this->app->make(MembershipFixture::class)->inGoodStanding(holder: $person);
        $this->app->make(SignedAgreementFixture::class)->current($person);

        return $person;
    }

    /**
     * A new code of a person's badge, as their phone shows it now.
     *
     * @param  Person  $person  Whose it is.
     */
    private function badgeOf(Person $person): string
    {
        $this->badges ??= $this->app->make(BadgeCodes::class);

        return $this->badges->codeOf($person);
    }

    /**
     * A badge's code of the production shape that nobody holds.
     */
    private function unknownCode(): string
    {
        return PhoneKey::make()->code($this->ids->next()->value, $this->ids->next()->value, now()->getTimestamp());
    }

    /**
     * Check a code with start, as a reader does.
     *
     * @param  string  $code  The code.
     * @param  string  $key  The reader's key.
     */
    private function scan(string $code, string $key): void
    {
        $this->callOperation('POST', '/api/v1/access/check', ['credential' => $code, 'action' => 'start'], $this->withKey($key))->assertStatus(200);
    }

    /**
     * A page of the access record.
     *
     * @param  string  $query  The query, without its question mark.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function list(string $query, array $as): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/accessRecords'.($query === '' ? '' : '?'.$query), headers: $as);
    }

    /**
     * Every page of the access record, one check a page, each page but the last full.
     *
     * @param  string  $query  The filters, without the page's.
     * @param  array<string, string>  $as  The caller's headers.
     * @return array<string, ?string> The checks' hardware ids, by the check's id, in the list's order.
     */
    private function walked(string $query, array $as): array
    {
        $walked = [];
        $cursor = null;
        do {
            $response = $this->list(ltrim($query.'&limit=1'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), '&'), $as)->assertStatus(200);
            $items = (array) $response->json('items');
            $cursor = $response->json('nextCursor');
            if (is_string($cursor)) {
                $this->assertCount(1, $items, 'A page that is not the last is full.');
            }
            foreach ($items as $item) {
                $this->assertIsArray($item);
                $hardware = $item['hardware'] ?? null;
                $walked[(string) $item['id']] = is_array($hardware) ? (string) $hardware['id'] : null;
            }
        } while (is_string($cursor));

        return $walked;
    }

    /**
     * How many sensitive reads the trail holds on a person.
     *
     * @param  Person  $person  The person.
     */
    private function readsOf(Person $person): int
    {
        return DB::table('audit_entries')->where('record_public_id', $person->public_id)->where('type', 'sensitiveRead')->count();
    }
}
