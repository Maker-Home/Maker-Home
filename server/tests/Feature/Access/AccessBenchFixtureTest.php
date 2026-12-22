<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\People\PersonRepository;
use App\Enums\Access\ToolSessionMode;
use App\Enums\Catalogue\HardwareLayout;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\Permission;
use App\Enums\Memberships\MembershipStatus;
use App\Models\Access\ToolSession;
use App\Models\AccessCards\AccessCard;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Models\Tools\ToolCertification;
use App\Services\Access\CredentialResolvers;
use App\Services\Areas\Areas;
use App\Services\Hardware\HardwareService;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Settings\StoredSettings;
use App\Services\Tools\Tools;
use App\Support\Access\ToolSessionState;
use App\Support\IntegrationKeys\IntegrationKeySettings;
use App\Support\People\UpdateDetailsRequest;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Database\Fixtures\AccessBenchFixture;
use Database\Fixtures\SampleAdminFixture;
use Database\Fixtures\Samples\SampleAreas;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Memberships\MembershipsTestCase;
use Tests\Support\Database\ClassDatabaseOfItsOwn;
use Tests\Support\Hardware\BuildingNetwork;

/**
 * The samples a reader on a bench needs (docs/design.md ACC-4, ACC-8, D209), as `mh db load-samples` makes
 * them: a reader named Sample reader, which is hardware with the words it shows, whose key holds the
 * access check, made by the sample admin and not expected to call; one sample person in each standing the
 * check answers for a person, each but the member under 16 with one access card of a known number that
 * resolves to them, and no printed code. Loading them twice makes the set once, each person stays in their
 * standing years on, and the command prints the key and each person with their card, and that anyone who
 * can reach the server can use them, each time. The
 * building's network that lists nothing is set to a development site's, so the bench reader is answered
 * from an address of the containers' network, and a list someone set is kept. A check-in tablet, not set up,
 * waits at the bench's area, and a wall display showing who's here, not set up, at the site. A load after
 * one that gave its people made-up addresses finds each again, by their card or as their guardian's child,
 * makes nobody, assigns no card twice and gives each their sample address. Where an admin revoked the
 * bench reader's key, a revoke being an admin's own act, each later load leaves the reader exactly as it is,
 * makes no key, says so, and ends well.
 */
final class AccessBenchFixtureTest extends MembershipsTestCase
{
    use ClassDatabaseOfItsOwn;

    /** The standing each sample person is in, by their key; null for none. */
    private const array STANDINGS = [
        AccessBenchFixture::GOOD_STANDING => MembershipStatus::Good,
        AccessBenchFixture::IN_GRACE => MembershipStatus::Grace,
        AccessBenchFixture::SUSPENDED => MembershipStatus::Suspended,
        AccessBenchFixture::NO_MEMBERSHIP => null,
        AccessBenchFixture::NOT_JOINED_YET => MembershipStatus::Pending,
        AccessBenchFixture::LAPSED => MembershipStatus::Lapsed,
    ];

    public function test_loading_the_samples_twice_makes_the_set_once_and_says_what_there_is_each_time(): void
    {
        [$firstExit, $first] = $this->runCommand('mh:db:load-samples');
        $peopleAfterTheFirst = $this->stored(Person::class)->count();
        [$secondExit, $second] = $this->runCommand('mh:db:load-samples');

        $this->assertSame([0, 0], [$firstExit, $secondExit], $first.$second);
        $sampleAdmin = $this->app->make(SampleAdminFixture::class)->sampleAdmin()->public_id;
        $this->assertSame(1, $this->stored(IntegrationKey::class)->where('name', AccessBenchFixture::KEY_NAME)->where('made_by_person', $sampleAdmin)->whereNull('revoked_at')->count(), 'Other tests of the run make keys of that name; the sample admin makes one.');
        // Other tests of the run make people of any name, so the people are counted, not looked for by name:
        // the next test holds each card to its own person's name.
        $this->assertSame($peopleAfterTheFirst, $this->stored(Person::class)->count(), 'The second load makes nobody.');
        foreach ([$first, $second] as $output) {
            $this->assertSame(1, substr_count($output, AccessBenchFixture::KEY));
            foreach (AccessBenchFixture::CARDS as $key => $number) {
                [$name, $status] = AccessBenchFixture::PEOPLE[$key];
                $this->assertSame(1, substr_count($output, AccessBenchFixture::CARD_NAME." for {$name}, {$status}: {$number}"));
            }
            [$name, $status] = AccessBenchFixture::PEOPLE[AccessBenchFixture::UNDER_16];
            $this->assertSame(1, substr_count($output, "{$name}, {$status}, holds no sample card and is reached by a badge."));
            $this->assertStringNotContainsString('mhc_', $output, 'No printed code is made or printed.');
            $this->assertSame(1, substr_count($output, 'Anyone who can reach this server can use this key and these cards, since they are in the repository.'));
        }
    }

    public function test_a_load_after_one_that_gave_made_up_addresses_makes_nobody_again_and_assigns_no_card_twice(): void
    {
        $bench = $this->app->make(AccessBenchFixture::class);
        $records = $this->app->make(PersonRepository::class);
        $bench->bench();
        $found = [];
        foreach (array_keys(AccessBenchFixture::PEOPLE) as $key) {
            $person = $bench->personOf($key);
            $this->assertInstanceOf(Person::class, $person);
            $found[$key] = $person->id;
            $this->assertNotInstanceOf(Refusal::class, $records->updateDetails($person, new UpdateDetailsRequest(changesEmail: true, email: 'person-'.bin2hex(random_bytes(4)).'@example.org', emailConfirmed: true)));
        }
        $people = $this->stored(Person::class)->count();
        $cards = $this->stored(AccessCard::class)->count();

        $bench->bench();

        $this->assertSame([$people, $cards], [$this->stored(Person::class)->count(), $this->stored(AccessCard::class)->count()], 'Nobody is made again and no card is assigned twice.');
        foreach ($found as $key => $id) {
            $person = $bench->personOf($key);
            $this->assertSame($id, $person?->id, "The person of {$key} is found again.");
            $this->assertSame(AccessBenchFixture::addressOf($key), $records->getEmail($person)?->value, "The person of {$key} is given their sample address.");
        }
    }

    public function test_each_sample_card_resolves_to_a_person_who_stands_as_the_lines_say_now_and_years_on(): void
    {
        $this->runCommand('mh:db:load-samples');
        $statuses = $this->app->make(MembershipStatuses::class);
        $bench = $this->app->make(AccessBenchFixture::class);

        foreach ([0, 5 * 365] as $daysOn) {
            $this->travel($daysOn)->days();
            foreach (self::STANDINGS as $key => $status) {
                $holder = $this->app->make(CredentialResolvers::class)->resolve(AccessBenchFixture::CARDS[$key], now()->toDateTimeImmutable())?->personId->value;
                $this->assertNotNull($holder, "The card of {$key} resolves.");
                $person = $this->stored(Person::class)->where('public_id', $holder)->sole();
                $this->assertSame([AccessBenchFixture::PEOPLE[$key][0], $bench->personOf($key)?->id], [$person->display_name, $person->id]);
                $this->assertSame($status, $statuses->getStatusAt($person, now()->toDateTimeImmutable())->status, AccessBenchFixture::PEOPLE[$key][1]." stands so {$daysOn} days on.");
            }
            $this->travelBack();
        }
    }

    public function test_the_bench_reader_is_hardware_whose_key_holds_the_readers_preset_made_by_the_sample_admin(): void
    {
        $this->runCommand('mh:db:load-samples');
        $keys = $this->app->make(IntegrationKeyService::class);
        $key = $keys->liveKeyOf(AccessBenchFixture::KEY);

        $this->assertNotNull($key);
        $this->assertSame(AccessBenchFixture::KEY_NAME, $key->name);
        $this->assertSame(120, $key->heartbeat_interval_seconds, 'The reader\'s preset pace.');
        $this->assertSame(['buildingNetwork' => true, 'ranges' => []], $key->allowedNetworks()?->toStored(), 'The building\'s network.');
        $this->assertNull($key->expires_at);
        $this->assertSame($this->app->make(SampleAdminFixture::class)->sampleAdmin()->public_id, $key->made_by_person);
        $this->assertSame([Permission::AccessAccessCheck, Permission::AccessToolSessionEnd], $keys->listGrantedPermissions($key->publicId()));
        $reader = $this->app->make(HardwareService::class)->ofKey($key);
        $this->assertInstanceOf(Hardware::class, $reader, 'The bench reader is hardware, and its key stands for it.');
        $this->assertSame([AccessBenchFixture::KEY_NAME, HardwareType::Reader, AccessBenchFixture::SCREEN_LAYOUT], [$reader->name, $reader->typeOf(), $reader->screen()->layout]);
        $this->assertSame(AccessBenchFixture::SCREEN_VALUES, $reader->screen()->values);
        $this->assertSame(AccessBenchFixture::READER_AREA, $reader->area?->name, 'The bench reader is placed at the building.');
    }

    public function test_the_sample_load_adds_one_check_in_tablet_at_the_benchs_area_not_set_up(): void
    {
        $this->runCommand('mh:db:load-samples');
        $this->runCommand('mh:db:load-samples');

        $tablets = $this->stored(Hardware::class)->where('type', HardwareType::CheckInTablet->value)->where('name', AccessBenchFixture::TABLET_NAME)->get();
        $this->assertCount(1, $tablets, 'A second load adds no second tablet.');
        $tablet = $tablets->sole();
        $this->assertSame(AccessBenchFixture::READER_AREA, $tablet->area?->name);
        $this->assertSame(0, $this->stored(IntegrationKey::class)->where('hardware_id', $tablet->id)->count(), 'It is not set up.');
    }

    public function test_the_sample_load_adds_one_wall_display_at_the_site_showing_who_is_here_not_set_up(): void
    {
        $this->runCommand('mh:db:load-samples');
        $this->runCommand('mh:db:load-samples');

        $displays = $this->stored(Hardware::class)->where('type', HardwareType::WallDisplay->value)->where('name', AccessBenchFixture::WALL_DISPLAY_NAME)->get();
        $this->assertCount(1, $displays, 'A second load adds no second wall display.');
        $display = $displays->sole();
        $this->assertSame([AccessBenchFixture::SITE, HardwareLayout::WhosHere->value, []], [$display->area?->name, $display->screen()->layout, $display->screen()->values]);
        $this->assertSame(0, $this->stored(IntegrationKey::class)->where('hardware_id', $display->id)->count(), 'It is not set up.');
    }

    public function test_the_sample_load_adds_a_site_with_its_address_a_building_inside_it_with_nine_areas_inside_that_and_twelve_tools(): void
    {
        $this->runCommand('mh:db:load-samples');
        $areas = $this->app->make(Areas::class);
        $samples = $this->app->make(SampleAreas::class);

        $site = $samples->site();
        $this->assertNotNull($site);
        $this->assertNull($site->parent_id, 'The site is at the top.');
        $this->assertEquals(AccessBenchFixture::siteAddress(), $site->ownAddress());
        $building = $samples->named(AccessBenchFixture::READER_AREA);
        $this->assertNotNull($building);
        $this->assertSame($site->id, $building->parent_id, 'The building is inside the site.');
        foreach (AccessBenchFixture::PLACES as $name => $inside) {
            $area = $samples->named($name);
            $this->assertNotNull($area, $name);
            $this->assertSame($building->id, $area->parent_id, $name);
            foreach (array_keys($inside) as $room) {
                $this->assertSame($area->id, $samples->named($room)?->parent_id, $room);
            }
        }
        $rooms = array_merge(...array_values(array_map(array_keys(...), AccessBenchFixture::PLACES)));
        $tools = array_merge(...array_values(array_map(static fn (array $inside): array => array_merge([], ...array_values($inside)), AccessBenchFixture::PLACES)));
        $this->assertSame([9, 12], [count(AccessBenchFixture::PLACES) + count($rooms), count($tools)]);
        $inBuilding = $this->app->make(Tools::class)->listQuery($areas->keysWithin([$building->public_id]), null, null)->count();
        $this->assertSame(count($tools) + 1, $inBuilding, 'Every sample tool is in an area inside the building, the laser cutter in its own room among them.');
        $this->assertSame(4, count($samples->named('Wood room')?->chain()->areas ?? []), 'A room is on the fourth level, the deepest.');
        $this->assertSame($site->id, $samples->named('Wood room')?->chain()->addressHolder()?->id, 'A room takes the site\'s address.');
    }

    public function test_the_sample_load_adds_the_laser_cutter_in_its_room_and_the_soldering_station_on_only_and_a_second_load_adds_no_session(): void
    {
        $this->runCommand('mh:db:load-samples');
        $tools = $this->app->make(Tools::class);
        $samples = $this->app->make(SampleAreas::class);
        $key = $this->app->make(IntegrationKeyService::class)->liveKeyOf(AccessBenchFixture::KEY);
        $this->assertNotNull($key);
        $sessions = $this->stored(ToolSession::class)->where('integration_key_id', $key->id)->count();
        $this->runCommand('mh:db:load-samples');

        $laser = $tools->named(AccessBenchFixture::LASER);
        $this->assertNotNull($laser);
        $this->assertSame([ToolSessionMode::OnAndOff, Tool::SESSION_SECONDS], [$laser->sessionMode(), $laser->sessionSeconds()]);
        $room = $samples->named(AccessBenchFixture::LASER_ROOM);
        $this->assertSame([$room?->id, $samples->named('Electronics lab')?->id], [$laser->area_id, $room?->parent_id]);
        $this->assertSame(1, $this->stored(Tool::class)->where('name', AccessBenchFixture::LASER)->count(), 'Made once.');
        $this->assertSame(0, $this->stored(ToolCertification::class)->where('tool_id', $laser->id)->count(), 'With no certification of its own.');
        $soldering = $tools->named(AccessBenchFixture::ON_ONLY_TOOL);
        $this->assertSame([ToolSessionMode::OnOnly, AccessBenchFixture::ON_ONLY_SECONDS], [$soldering?->sessionMode(), $soldering?->sessionSeconds()]);
        $this->assertSame($sessions, $this->stored(ToolSession::class)->where('integration_key_id', $key->id)->count(), 'A second load adds no session.');
        $now = CarbonImmutable::now();
        foreach ($this->stored(ToolSession::class)->where('integration_key_id', $key->id)->get() as $session) {
            $this->assertFalse(ToolSessionState::of($session, $now)->open, 'None is open.');
            $this->assertTrue($session->started_at->greaterThan($now->subDays(61)));
        }
        $this->assertLessThanOrEqual(1, $this->stored(ToolSession::class)->where('integration_key_id', $key->id)->where('tool_id', $soldering?->id)->whereNull('ended_at')->count(), 'At most one session of the tool that runs on only ran to its limit.');
    }

    public function test_after_the_sample_load_the_bench_readers_key_reads_its_state_from_a_development_sites_network(): void
    {
        BuildingNetwork::set([]);
        $stored = $this->app->make(StoredSettings::class);

        $this->runCommand('mh:db:load-samples');

        $stored->refresh();
        $this->assertSame(AccessBenchFixture::BUILDING_NETWORK, $stored->structured(IntegrationKeySettings::BUILDING_NETWORK_RANGES));
        $this->settings->set(IntegrationKeySettings::BUILDING_NETWORK_RANGES, $stored->structured(IntegrationKeySettings::BUILDING_NETWORK_RANGES));
        $this->withServerVariables(['REMOTE_ADDR' => '172.16.0.5']);
        $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: ['MH-Integration-Key' => AccessBenchFixture::KEY])->assertStatus(200)
            ->assertJsonPath('name', AccessBenchFixture::KEY_NAME)->assertJsonPath('hardware.state', 'online')->assertJsonPath('heartbeatIntervalSeconds', 120);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.5']);
        $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: ['MH-Integration-Key' => AccessBenchFixture::KEY])->assertStatus(403)->assertJsonPath('error.code', 'addressNotAllowed');

        BuildingNetwork::set(['192.0.2.0/24']);
        $this->runCommand('mh:db:load-samples');
        $stored->refresh();
        $this->assertSame(['192.0.2.0/24'], $stored->structured(IntegrationKeySettings::BUILDING_NETWORK_RANGES), 'A list someone set is kept.');
    }

    public function test_loads_after_the_bench_readers_key_was_revoked_leave_the_reader_as_it_is_and_end_well(): void
    {
        // A second factor is proven outside any transaction, so the admin is signed in before it.
        $admin = $this->signedIn([Permission::SystemIntegrationKeyView, Permission::SystemIntegrationKeyDelete])[1];
        // The other tests of the class read the bench reader, so the revoke and the loads after it are rolled back.
        DB::beginTransaction();
        try {
            $this->loadsAfterTheRevoke($admin);
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Load the samples, revoke the bench reader's key as an admin does, and load them twice more.
     *
     * @param  array<string, string>  $admin  The headers of an admin who may revoke a key.
     */
    private function loadsAfterTheRevoke(array $admin): void
    {
        [$exit, $output] = $this->runCommand('mh:db:load-samples');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString(AccessBenchFixture::KEY, $output);
        $keys = $this->app->make(IntegrationKeyService::class);
        $known = $keys->liveKeyOf(AccessBenchFixture::KEY);
        $this->assertInstanceOf(IntegrationKey::class, $known);
        $reader = $this->app->make(HardwareService::class)->ofKey($known);
        $this->assertInstanceOf(Hardware::class, $reader);

        $this->callOperationFromRead('DELETE', '/api/v1/integrationKeys/'.$known->public_id, headers: $admin)->assertStatus(200)->assertJsonPath('state', 'revoked');
        $this->assertNull($keys->liveKeyOf(AccessBenchFixture::KEY));

        foreach ([1, 2] as $load) {
            [$exit, $output] = $this->runCommand('mh:db:load-samples');
            $this->assertSame(0, $exit, $output);
            $this->assertStringContainsString('The bench reader\'s key was revoked, so it is left as it is.', $output, "Load {$load} says so.");
            $this->assertStringNotContainsString(AccessBenchFixture::KEY, $output, 'The revoked key is not offered.');
            $this->assertStringNotContainsString('mhk_', $output, 'No key\'s text is printed.');
            $this->assertSame(0, $this->stored(IntegrationKey::class)->where('hardware_id', $reader->id)->whereNull('revoked_at')->count(), 'The reader has no key that works.');
            $this->assertSame(1, $this->stored(IntegrationKey::class)->where('hardware_id', $reader->id)->count(), 'No key is made.');
            $stood = $this->stored(Hardware::class)->whereKey($reader->id)->sole();
            $this->assertFalse($this->app->make(HardwareService::class)->getDetails([$stood])[$stood->id]->state->hasWorkingKey());
        }
    }
}
