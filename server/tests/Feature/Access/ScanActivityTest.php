<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Contracts\Activity\ActivitySource;
use App\Contracts\People\PersonMerger;
use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\LimitedReach;
use App\Enums\Activity\ActivityType;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Activity\ListPersonActivityRequest;
use App\Models\Access\AccessRecord;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\Access\AccessRecords;
use App\Services\Access\ScanActivitySource;
use App\Services\Activity\ActivitySources;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Activity\ActivityBound;
use App\Support\Activity\ActivityLine;
use App\Support\Api\Caller;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\RoleDefinition;
use Carbon\CarbonImmutable;
use Database\Fixtures\MembershipFixture;
use Database\Fixtures\PersonFixture;
use Database\Fixtures\SignedAgreementFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Feature\Areas\AreasTestCase;
use Tests\Support\Access\WithheldReach;
use Tests\Support\Badges\BadgeCodes;

/**
 * The scans in a person's activity (docs/design.md ADM-2, ACC-13, SEC-8, SEC-59, AUD-2, MEM-14), through
 * the whole API layer with the real source over real checks, the clock stopped: an allowed and a refused
 * line with their facts, a line at a tool and one at an area with their place and key, newest first; a
 * tool or an area the caller may not see left out; the scans held back without a reauthentication and
 * shown with one; a caller without the access record's permission given none; one sensitive read on the
 * person for each call that asked the source, none where it was held back and none for the caller's own;
 * nothing scanned in any line; two pages that neither repeat nor skip; a merged person's scans under the
 * person kept; a page read in the same number of statements whatever its limit; the key that asked named
 * only to a caller who may see integration keys; a caller limited to an area given its scans alone; and
 * an integration key that holds the permissions reading them.
 */
final class ScanActivityTest extends AreasTestCase
{
    private CarbonImmutable $now;

    /** Each person's badge, a phone enrolled for them at their first code. */
    private ?BadgeCodes $badges = null;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::now()->startOfSecond();
        $this->travelTo($this->now);
    }

    public function test_allowed_and_refused_lines_carry_their_facts_place_and_key_newest_first_and_nothing_scanned(): void
    {
        $admin = $this->recordReader();
        $areaId = $this->area($admin['headers']);
        $toolId = $this->tool($admin['headers'], $areaId);
        $atTool = $this->readerAt($admin['headers'], 'tool', $toolId);
        $atArea = $this->readerAt($admin['headers'], 'area', $areaId);
        $member = $this->member();
        $nonmember = $this->app->make(PersonFixture::class)->person();
        $refusedCode = $this->badgeOf($nonmember);
        $code = $this->badgeOf($member);
        $this->scan($code, $atTool['key']);
        $this->travelTo($this->now->addMinute());
        $this->scan($this->badgeOf($member), $atArea['key']);
        $this->scan($refusedCode, $atArea['key']);

        $response = $this->activity($member, $admin['headers'])->assertStatus(200);

        $this->assertSame(['scan', 'scan'], $response->json('items.*.type'));
        $this->assertSame(['allowed', 'allowed'], $response->json('items.*.what'));
        [$atAreaLine, $atToolLine] = (array) $response->json('items');
        $this->assertSame($this->recordIdsOf($member), [$atAreaLine['recordId'], $atToolLine['recordId']], 'Newest first.');
        $this->assertSame(['credentialType' => 'badge', 'areaId' => $areaId, 'area' => $this->areaName($areaId)], ApiTestCase::withoutTags($atAreaLine['facts']));
        $this->assertSame([$areaId, $this->keyOf($atAreaLine['recordId'])], [$atAreaLine['place'], $atAreaLine['byKey']]);
        $this->assertSame(['credentialType' => 'badge', 'toolId' => $toolId, 'tool' => $this->toolName($toolId)], ApiTestCase::withoutTags($atToolLine['facts']));
        $this->assertSame([null, $this->keyOf($atToolLine['recordId'])], [$atToolLine['place'], $atToolLine['byKey']]);
        $this->assertNotSame($atAreaLine['byKey'], $atToolLine['byKey']);
        $this->assertStringNotContainsString($code, (string) $response->getContent(), 'Nothing scanned is in a line.');

        $refused = $this->activity($nonmember, $admin['headers'])->assertStatus(200);
        $refused->assertJsonPath('items.0.what', 'refused')->assertJsonCount(1, 'items');
        $this->assertSame(['credentialType', 'reason', 'areaId', 'area'], array_keys((array) $refused->json('items.0.facts')));
        $this->assertSame($this->stored(AccessRecord::class)->where('person_id', $nonmember->id)->sole()->getAttribute('reason')?->value, $refused->json('items.0.facts.reason'));
        $this->assertStringNotContainsString($refusedCode, (string) $refused->getContent());
    }

    public function test_a_tool_or_an_area_the_caller_may_not_see_is_left_out_of_the_facts_and_the_place(): void
    {
        $admin = $this->recordReader();
        $areaId = $this->area($admin['headers']);
        $toolId = $this->tool($admin['headers'], $areaId);
        $person = $this->member();
        $this->scan($this->badgeOf($person), $this->readerAt($admin['headers'], 'tool', $toolId)['key']);
        $this->scan($this->badgeOf($person), $this->readerAt($admin['headers'], 'area', $areaId)['key']);
        $this->app->instance(LimitedReach::class, new WithheldReach($this->app->make(LimitedReach::class), [Permission::AccessToolView, Permission::AccessAreaView]));

        $items = (array) $this->activity($person, $admin['headers'])->assertStatus(200)->json('items');

        $this->assertCount(2, $items, 'The record\'s own permission is held for every record.');
        foreach ($items as $item) {
            $this->assertSame(['credentialType' => 'badge'], ApiTestCase::withoutTags($item['facts']));
            $this->assertNull($item['place']);
            $this->assertNotNull($item['byKey']);
        }
    }

    public function test_the_scans_are_held_back_without_a_reauthentication_and_each_call_that_asks_them_records_one_read(): void
    {
        $admin = $this->recordReader();
        $person = $this->member();
        $this->scan($this->badgeOf($person), $this->reader($admin['headers'])['key']);
        $this->scan($this->badgeOf($person), $this->reader($admin['headers'])['key']);
        $before = $this->readsOf($person);
        $this->reauthentications->given = false;

        $held = $this->activity($person, $admin['headers'])->assertStatus(200);

        $held->assertJsonPath('waitingOnReauthentication', ['scan'])->assertJsonPath('items', []);
        $this->assertContains('scan', (array) $held->json('offeredTypes'));
        $this->assertSame($before, $this->readsOf($person), 'A source held back was not asked, and nothing is recorded.');

        $this->reauthentications->given = true;
        $shown = $this->activity($person, $admin['headers'])->assertStatus(200);
        $shown->assertJsonPath('waitingOnReauthentication', [])->assertJsonCount(2, 'items');
        $this->assertSame($before + 1, $this->readsOf($person), 'One read a call, however many scans it gives.');
        $this->activity($person, $admin['headers'], 'types=scan')->assertStatus(200);
        $this->assertSame($before + 2, $this->readsOf($person), 'Each call that asks the scans is a reading.');
        $this->activity($person, $admin['headers'], 'types=change')->assertStatus(200);
        $this->assertSame($before + 2, $this->readsOf($person), 'A call that does not ask the scans records none.');
        $nobody = $this->app->make(PersonFixture::class)->person();
        $nobodyBefore = $this->readsOf($nobody);
        $this->activity($nobody, $admin['headers'], 'types=scan')->assertStatus(200)->assertJsonPath('items', []);
        $this->assertSame($nobodyBefore + 1, $this->readsOf($nobody), 'The look-up is the act, whatever it finds.');
    }

    public function test_the_caller_reading_their_own_scans_records_no_read(): void
    {
        $admin = $this->recordReader();
        $this->app->make(MembershipFixture::class)->inGoodStanding(holder: $admin['person']);
        $this->scan($this->badgeOf($admin['person']), $this->reader($admin['headers'])['key']);
        $before = $this->readsOf($admin['person']);

        $this->activity($admin['person'], $admin['headers'], 'types=scan')->assertStatus(200)->assertJsonCount(1, 'items');

        $this->assertSame($before, $this->readsOf($admin['person']));
    }

    public function test_a_caller_without_the_access_records_permission_is_given_no_scan_and_the_type_is_not_offered(): void
    {
        $reader = $this->recordReader();
        $person = $this->member();
        $this->scan($this->badgeOf($person), $this->reader($reader['headers'])['key']);
        $viewer = $this->admin([Area::Members->value => Level::View]);
        $before = $this->readsOf($person);

        $response = $this->activity($person, $viewer['headers'])->assertStatus(200);

        $this->assertNotContains('scan', (array) $response->json('offeredTypes'));
        $this->assertNotContains('scan', (array) $response->json('items.*.type'));
        $response->assertJsonPath('waitingOnReauthentication', []);
        $this->assertSame($before, $this->readsOf($person));
    }

    public function test_two_pages_neither_repeat_nor_skip_and_a_page_takes_the_same_statements_whatever_its_limit(): void
    {
        $admin = $this->recordReader();
        $areaId = $this->area($admin['headers']);
        $readers = [$this->readerAt($admin['headers'], 'area', $areaId), $this->readerAt($admin['headers'], 'tool', $this->tool($admin['headers'], $areaId))];
        $person = $this->member();
        foreach ([0, 0, 0, 1, 1, 2] as $index => $minutes) {
            $this->travelTo($this->now->addMinutes($minutes));
            $this->scan($this->badgeOf($person), $readers[$index % 2]['key']);
        }
        $whole = $this->activity($person, $admin['headers'], 'types=scan')->assertStatus(200)->json('items.*.recordId');
        $this->assertSame($this->recordIdsOf($person), $whole, 'Newest first, and at one moment by the record\'s id, the greater first.');

        $seen = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $this->activity($person, $admin['headers'], 'types=scan&limit=2'.($cursor === null ? '' : '&cursor='.urlencode($cursor)))->assertStatus(200);
            $seen = [...$seen, ...$page->json('items.*.recordId')];
            $cursor = $page->json('nextCursor');
            $pages++;
        } while (is_string($cursor) && $pages < 10);
        $this->assertSame(3, $pages);
        $this->assertSame($whole, $seen, 'The pages together are the list in one page.');

        $this->assertSame(array_fill(0, 3, 4), array_map(fn (int $limit): int => $this->statementsOf($person, $admin['headers'], $limit), [2, 4, 6]), 'The checks, then their tools, areas and keys, once each, whatever the limit.');
    }

    public function test_a_merged_persons_scans_are_read_under_the_person_kept(): void
    {
        $admin = $this->recordReader();
        $reader = $this->reader($admin['headers'])['key'];
        $kept = $this->member();
        $merged = $this->member();
        $this->scan($this->badgeOf($merged), $reader);
        $this->travelTo($this->now->addMinute());
        $this->scan($this->badgeOf($kept), $reader);
        $mergedRecord = $this->stored(AccessRecord::class)->where('person_id', $merged->id)->sole()->getAttribute('public_id');
        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $items = $this->activity($kept, $admin['headers'], 'types=scan')->assertStatus(200)->json('items.*.recordId');

        $this->assertCount(2, $items);
        $this->assertSame($mergedRecord, $items[1]);
    }

    public function test_the_key_that_asked_is_named_only_to_a_caller_who_may_see_integration_keys(): void
    {
        $maker = $this->recordReader();
        $person = $this->member();
        $this->scan($this->badgeOf($person), $this->reader($maker['headers'])['key']);
        $record = $this->recordIdsOf($person)[0];

        $without = $this->activity($person, $this->recordReader(seesKeys: false)['headers'])->assertStatus(200);
        $with = $this->activity($person, $maker['headers'])->assertStatus(200);

        $without->assertJsonCount(1, 'items')->assertJsonPath('items.0.byKey', null);
        $with->assertJsonPath('items.0.byKey', $this->keyOf($record));
    }

    public function test_a_steward_is_not_offered_the_scans_and_the_source_keeps_a_limited_reach_to_its_area(): void
    {
        $admin = $this->recordReader();
        $own = $this->area($admin['headers']);
        $other = $this->area($admin['headers']);
        $person = $this->member();
        $this->scan($this->badgeOf($person), $this->readerAt($admin['headers'], 'area', $own)['key']);
        $this->scan($this->badgeOf($person), $this->readerAt($admin['headers'], 'tool', $this->tool($admin['headers'], $own))['key']);
        $this->scan($this->badgeOf($person), $this->readerAt($admin['headers'], 'area', $other)['key']);
        $steward = $this->callers->admin();
        $this->giveRole($steward['person'], [Area::Access->value => Level::Manage], new HoldingLimit(HoldingLimitType::Area, $own));
        $this->giveRole($steward['person'], [Area::Members->value => Level::View]);

        $offered = $this->activity($person, $steward['headers'])->assertStatus(200);
        $stewardCaller = $this->callers->caller($steward['person']);
        $source = new ScanActivitySource($this->app->make(AccessRecords::class), $this->app->make(PermissionAnswer::class), fn (): Caller => $stewardCaller);
        $lines = $source->lines($person, ActivityBound::newest(), 10);

        // A holding limited to areas reaches no person, so the list does not offer the scans to a steward.
        $this->assertNotContains('scan', (array) $offered->json('offeredTypes'));
        $this->assertNotContains('scan', array_column((array) $offered->json('items'), 'type'));
        $this->assertCount(2, $lines, 'Asked for a steward, the source gives the check at the area and the one at its tool; not the one elsewhere.');
        $this->assertSame([$own], array_values(array_filter(array_map(static fn (ActivityLine $line): ?string => $line->facts['areaId'] ?? null, $lines))));
        $this->assertCount(3, (array) $this->activity($person, $admin['headers'])->json('items'));
    }

    public function test_an_integration_key_that_holds_the_permissions_reads_the_scans_and_its_reading_is_recorded(): void
    {
        $maker = $this->admin([Area::Access->value => Level::Manage, Area::Members->value => Level::Manage, Area::System->value => Level::Manage], [Permission::ReportsReportRunExportPersonalData]);
        $person = $this->member();
        $this->scan($this->badgeOf($person), $this->reader($maker['headers'])['key']);
        $key = $this->makeKey($maker['headers'], ['members.activity.view', 'members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view', 'access.accessRecord.view', 'access.toolSession.view', 'system.integrationKey.view'], ['expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\\TH:i:s\\Z')]);
        $before = $this->readsOf($person);
        $this->reauthentications->given = false;

        $response = $this->activity($person, $this->withKey($key['key']))->assertStatus(200);

        $response->assertJsonCount(1, 'items')->assertJsonPath('items.0.what', 'allowed')->assertJsonPath('waitingOnReauthentication', []);
        $this->assertNotNull($response->json('items.0.byKey'));
        $this->assertSame($before + 1, $this->readsOf($person));
    }

    public function test_the_access_part_adds_the_scan_source(): void
    {
        $source = $this->app->make(ActivitySources::class)->sourceOf(ActivityType::Scan);

        $this->assertInstanceOf(ScanActivitySource::class, $source);
        $this->assertInstanceOf(ActivitySource::class, $source);
        $this->assertSame([Permission::AccessAccessRecordView, Permission::AccessToolSessionView, true], [$source->permission(), $source->asksReauthentication()]);
    }

    /**
     * Call an operation, as the base class does, forgetting the list's form request after it.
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
        $this->app->forgetInstance(ListPersonActivityRequest::class);

        return $response;
    }

    /**
     * An admin who manages access and sees members, which gives the activity list, and who sees the
     * system's records, integration keys among them, unless told otherwise.
     *
     * @param  bool  $seesKeys  Whether they may see integration keys.
     * @return array{personId: string, headers: array<string, string>, person: Person}
     */
    private function recordReader(bool $seesKeys = true): array
    {
        $admin = $this->admin([Area::Access->value => Level::Manage, Area::Members->value => Level::View, ...($seesKeys ? [Area::System->value => Level::View] : [])]);

        return ['personId' => $admin['person']->public_id, 'headers' => $admin['headers'], 'person' => $admin['person']];
    }

    /**
     * Give a person a role of the test's own at some levels, every other area at none.
     *
     * @param  Person  $person  The person.
     * @param  array<string, Level>  $levels  Area value to level.
     * @param  ?HoldingLimit  $limit  What the holding is limited to; null for every record.
     */
    private function giveRole(Person $person, array $levels, ?HoldingLimit $limit = null): void
    {
        $all = [];
        foreach (Area::cases() as $area) {
            $all[$area->value] = $levels[$area->value] ?? Level::None;
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Role '.$this->ids->next()->value, new AreaLevels($all), []));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($person, $role, null, ActedBy::system(), $limit));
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
     * A page of a person's activity: its scans, unless the query names other types.
     *
     * @param  Person  $person  The person.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $query  The query, without its question mark.
     * @return TestResponse<Response>
     */
    private function activity(Person $person, array $as, string $query = ''): TestResponse
    {
        // The scans alone unless the query names its types, so the changes an admin of the system sees stay out.
        $query = str_contains($query, 'types=') ? $query : 'types=scan'.($query === '' ? '' : '&'.$query);

        return $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/activity?'.$query, headers: $as);
    }

    /**
     * The ids of a person's checks, newest first and at one moment by id, the greater first, byte by byte.
     *
     * @param  Person  $person  The person.
     * @return list<string>
     */
    private function recordIdsOf(Person $person): array
    {
        $rows = array_map(static fn (AccessRecord $record): array => [$record->checked_at->format('Y-m-d H:i:s.u'), $record->public_id], $this->stored(AccessRecord::class)->where('person_id', $person->id)->get()->all());
        usort($rows, static fn (array $one, array $other): int => [$other[0], $other[1]] <=> [$one[0], $one[1]]);

        return array_map(static fn (array $row): string => $row[1], $rows);
    }

    /**
     * The id of the key that asked for a check.
     *
     * @param  string  $recordId  The check's id.
     */
    private function keyOf(string $recordId): string
    {
        $record = $this->stored(AccessRecord::class)->where('public_id', $recordId)->sole();

        return (string) $this->stored(IntegrationKey::class)->whereKey($record->getAttribute('integration_key_id'))->value('public_id');
    }

    /**
     * An area's name.
     *
     * @param  string  $areaId  The area's id.
     */
    private function areaName(string $areaId): string
    {
        return (string) DB::table('areas')->where('public_id', $areaId)->value('name');
    }

    /**
     * A tool's name.
     *
     * @param  string  $toolId  The tool's id.
     */
    private function toolName(string $toolId): string
    {
        return (string) DB::table('tools')->where('public_id', $toolId)->value('name');
    }

    /**
     * How many statements a first page of a person's scans takes over the access record and what its lines
     * name: the checks, their tools, their areas and their keys.
     *
     * @param  Person  $person  The person.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  int  $limit  The page's limit.
     */
    private function statementsOf(Person $person, array $as, int $limit): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->activity($person, $as, 'types=scan&limit='.$limit)->assertStatus(200)->assertJsonCount(min($limit, 6), 'items');
        DB::disableQueryLog();
        $count = count(array_filter(DB::getQueryLog(), static fn (array $query): bool => preg_match('/\\bfrom "(access_records|tools|areas|integration_keys)"/', ltrim((string) $query['query'])) === 1));
        DB::flushQueryLog();

        return $count;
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
