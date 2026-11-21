<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Contracts\People\PersonRecords;
use App\Enums\Access\AccessAction;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Models\Access\AccessRecord;
use App\Models\Areas\Area as AreaRecord;
use App\Models\People\Person;
use App\Services\Settings\StoredSettings;
use App\Support\Access\AccessSettings;
use App\Support\Access\AccessWords;
use App\Support\People\NewPerson;
use Carbon\CarbonImmutable;
use Database\Fixtures\SettingFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Feature\Areas\AreasTestCase;

/**
 * Reading who is in the building, `GET /presences` (docs/design.md HW-10, SEC-67, AUD-1, API-18, PRM-12):
 * a holder through a role, their personal token, a key given the permission and the key of a wall display
 * showing who's here are each answered; a member without it, their personal token, a key without it, a reader's key and a
 * frontend's key alone are each refused as for an operation that is not theirs; the person's id goes only
 * to a caller who may see people, and never to a screen; each item is the short name, the area at the top
 * and the moment, and nothing else; the filter keeps one area at the top and refuses any other; each read
 * is one audit entry with the count and no name; and the answer is never stored.
 */
final class ListPresencesTest extends AreasTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->app->make(SettingFixture::class)->set(AccessSettings::BUILDING_PRESENCE_SECONDS, AccessSettings::DEFAULT_BUILDING_PRESENCE_SECONDS);
        $this->app->make(StoredSettings::class)->refresh();
    }

    public function test_a_holder_their_personal_token_a_key_given_it_and_a_wall_display_showing_who_is_here_are_each_answered(): void
    {
        $holder = $this->holder();
        $building = $this->area($holder['headers']);
        $person = $this->inside($building, 'Ada Sample '.bin2hex(random_bytes(3)));
        $maker = $this->admin([Area::System->value => Level::Manage, Area::Access->value => Level::Manage], [Permission::AccessPresenceView, Permission::ReportsPersonalDataExport]);
        $key = $this->makeKey($maker['headers'], ['access.presence.view'], ['expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\\TH:i:s\\Z')]);
        $screen = $this->screen($holder['headers']);

        foreach ([
            'a holder through a role' => $holder['headers'],
            'their personal token' => $this->callers->withPersonalToken($holder['person'])['headers'],
            'a key given it' => $this->withKey($key['key']),
            "a wall display showing who's here" => $this->withKey($screen['key']),
        ] as $caller => $headers) {
            $answer = $this->list('', $headers)->assertStatus(200);
            $this->assertStringContainsString('no-store', (string) $answer->headers->get('Cache-Control'), $caller);
            $mine = $this->itemOf($answer, $person, $headers);
            $this->assertNotNull($mine, $caller);
            $this->assertSame(['etag', 'name', 'area', 'lastCheckAt'], array_slice(array_keys($mine), 0, 4), $caller);
            $this->assertSame(AccessWords::shortName($person->display_name), $mine['name'], $caller);
            $this->assertSame(['id' => $building, 'name' => $this->stored(AreaRecord::class)->where('public_id', $building)->value('name')], ApiTestCase::withoutTags($mine['area']), $caller);
        }
    }

    public function test_a_member_without_it_their_token_a_key_without_it_a_reader_and_a_frontends_key_are_refused(): void
    {
        $member = $this->admin([Area::Members->value => Level::Manage, Area::Access->value => Level::Manage]);
        $maker = $this->admin([Area::System->value => Level::Manage, Area::Access->value => Level::Manage], [Permission::SystemCallerAddressState]);
        $general = $this->makeKey($maker['headers'], ['access.check.start']);
        $frontend = $this->makeKey($maker['headers'], ['system.callerAddress.state']);
        $reader = $this->reader($maker['headers']);

        foreach ([
            'a member without it' => $member['headers'],
            'their personal token' => $this->callers->withPersonalToken($member['person'])['headers'],
            'a key without it' => $this->withKey($general['key']),
            "a reader's key" => $this->withKey($reader['key']),
            "a frontend's key alone" => $this->withKey($frontend['key']),
        ] as $caller => $headers) {
            $this->list('', $headers)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'access.presence.view');
        }
    }

    public function test_the_persons_id_goes_to_a_caller_who_may_see_people_and_to_no_screen(): void
    {
        $holder = $this->holder();
        $viewer = $this->admin([Area::Members->value => Level::View], [Permission::AccessPresenceView]);
        $building = $this->area($holder['headers']);
        $person = $this->inside($building, 'Bo Sample '.bin2hex(random_bytes(3)));
        $screen = $this->screen($holder['headers']);

        $seen = $this->itemOf($this->list('', $viewer['headers']), $person, $viewer['headers']);
        $notSeen = $this->itemOf($this->list('', $holder['headers']), $person, $holder['headers']);
        $onScreen = $this->itemOf($this->list('', $this->withKey($screen['key'])), $person, $this->withKey($screen['key']));

        $this->assertSame($person->public_id, $seen['personId'] ?? null, 'Members at view sees people.');
        $this->assertNotNull($notSeen);
        $this->assertArrayNotHasKey('personId', $notSeen, 'Without it, the field is left out.');
        $this->assertNotNull($onScreen);
        $this->assertSame(['etag', 'name', 'area', 'lastCheckAt'], array_keys($onScreen), 'A screen is given nothing more.');
    }

    public function test_the_filter_keeps_one_area_at_the_top_and_refuses_any_other(): void
    {
        $holder = $this->holder();
        $first = $this->area($holder['headers']);
        $second = $this->area($holder['headers']);
        $inner = $this->area($holder['headers'], $first);
        $one = $this->inside($first, 'Cy Sample '.bin2hex(random_bytes(3)));
        $two = $this->inside($second, 'Di Sample '.bin2hex(random_bytes(3)));

        $kept = $this->list('areaId='.$first, $holder['headers'])->assertStatus(200);
        $this->assertNotNull($this->itemOf($kept, $one, $holder['headers']));
        $this->assertNull($this->itemOf($kept, $two, $holder['headers']));
        $this->assertSame([$first], array_values(array_unique(array_map(static fn (array $item): string => $item['area']['id'], $kept->json('items')))));
        $this->list('areaId='.$inner, $holder['headers'])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->list('areaId='.$this->ids->next()->value, $holder['headers'])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->list('since=now', $holder['headers'])->assertStatus(400);
    }

    public function test_each_read_is_one_audit_entry_with_the_count_and_no_name(): void
    {
        $holder = $this->holder();
        $building = $this->area($holder['headers']);
        $person = $this->inside($building, 'Eli Sample '.bin2hex(random_bytes(3)));
        $before = $this->rosterEntries();

        $answer = $this->list('areaId='.$building, $holder['headers'])->assertStatus(200);

        $entries = $this->rosterEntries();
        $this->assertSame($before + 1, $entries, 'One entry for one read.');
        /** @var object{actor_person_id: ?string, operation_id: ?string, changes: string, type: string} $entry */
        $entry = DB::table('audit_entries')->where('record_type', 'buildingRoster')->orderByDesc('sequence')->first();
        $this->assertSame([$holder['personId'], 'listPresences', 'sensitiveRead'], [$entry->actor_person_id, $entry->operation_id, $entry->type]);
        $changes = (string) $entry->changes;
        $this->assertStringContainsString((string) count($answer->json('items')), $changes);
        $this->assertStringContainsString($building, $changes);
        $this->assertStringNotContainsString($person->display_name, $changes);
        $this->assertStringNotContainsString($person->public_id, $changes);

        $auditor = $this->admin([Area::System->value => Level::Manage]);
        $read = $this->callOperation('GET', '/api/v1/auditEntries?operationId=listPresences', headers: $auditor['headers'])->assertStatus(200);
        $this->assertContains(['type' => 'buildingRoster', 'id' => null, 'name' => 'buildingRoster'], ApiTestCase::withoutTags(array_map(static fn (array $item): array => $item['record'], $read->json('items'))), 'The trail reads the entry.');
    }

    /**
     * A person signed in whose role gives the permission and members at view, and access at manage to make areas.
     *
     * @return array{personId: string, headers: array<string, string>, person: Person}
     */
    private function holder(): array
    {
        $admin = $this->admin([Area::Access->value => Level::Manage], [Permission::AccessPresenceView]);

        return ['personId' => $admin['personId'], 'headers' => $admin['headers'], 'person' => $admin['person']];
    }

    /**
     * A wall display added and set up through the operations, showing who's here: its id and its key.
     *
     * @param  array<string, string>  $as  The admin's headers.
     * @return array{id: string, key: string}
     */
    private function screen(array $as): array
    {
        $added = $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Screen '.$this->ids->next()->value, 'type' => 'wallDisplay'], $as)->assertStatus(201);
        $key = (string) $this->handIn((string) $added->json('setUp.code'))->assertStatus(201)->json('key');
        $this->callOperationFromRead('PUT', '/api/v1/hardware/'.$added->json('hardware.id').'/screen', ['layout' => 'whosHere', 'values' => new \stdClass], $as)->assertStatus(200);

        return ['id' => (string) $added->json('hardware.id'), 'key' => $key];
    }

    /**
     * A person with an allowed scan at an area a minute ago.
     *
     * @param  string  $areaId  The area.
     * @param  string  $name  Their display name.
     */
    private function inside(string $areaId, string $name): Person
    {
        $id = $this->ids->next()->value;
        $person = $this->app->make(PersonRecords::class)->create(new NewPerson($name, CarbonImmutable::now()->subYears(30)->toDateTimeImmutable(), "person-{$id}@example.org"));
        $area = $this->stored(AreaRecord::class)->where('public_id', $areaId)->firstOrFail();
        DB::transaction(static function () use ($person, $area): void {
            (new AccessRecord(['action' => AccessAction::Start, 'person_id' => $person->id, 'credential_type' => AccessCredentialType::Badge, 'allowed' => true, 'reason' => null, 'checked_at' => CarbonImmutable::now()->subMinute(), 'area_id' => $area->id, 'waiver_not_asked' => false]))->save();
        });

        return $person;
    }

    /**
     * The item of a person on the roster, reading on through the pages; null where they are not on it.
     *
     * @param  TestResponse<Response>  $first  The first page.
     * @param  Person  $person  The person.
     * @param  array<string, string>  $headers  Who reads it.
     * @return ?array<string, mixed>
     */
    private function itemOf(TestResponse $first, Person $person, array $headers): ?array
    {
        $page = $first;
        while (true) {
            foreach ($page->json('items') as $item) {
                if ($item['name'] === AccessWords::shortName($person->display_name)) {
                    return $item;
                }
            }
            $next = $page->json('nextCursor');
            if (! is_string($next)) {
                return null;
            }
            $page = $this->list('cursor='.$next, $headers)->assertStatus(200);
        }
    }

    /**
     * How many reads of the roster the trail holds.
     */
    private function rosterEntries(): int
    {
        return DB::table('audit_entries')->where('record_type', 'buildingRoster')->count();
    }

    /**
     * Read the roster.
     *
     * @param  string  $query  The query, without its `?`.
     * @param  array<string, string>  $headers  Who calls.
     * @return TestResponse<Response>
     */
    private function list(string $query, array $headers): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/presences'.($query === '' ? '' : '?'.$query), headers: $headers);
    }
}
