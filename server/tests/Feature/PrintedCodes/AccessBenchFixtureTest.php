<?php

declare(strict_types=1);

namespace Tests\Feature\PrintedCodes;

use App\Contracts\Memberships\MembershipStandings;
use App\Enums\Catalogue\HardwareLayout;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\Permission;
use App\Enums\Memberships\Standing;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\PrintedCodes\PrintedCode;
use App\Services\Areas\Areas;
use App\Services\Hardware\HardwareService;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Settings\StoredSettings;
use App\Services\Tools\Tools;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\IntegrationKeys\IntegrationKeySettings;
use App\Support\PrintedCodes\PrintedCodeText;
use App\Support\Registrations\RegistrationSettings;
use Database\Fixtures\AccessBenchFixture;
use Database\Fixtures\SampleAdminFixture;
use Database\Fixtures\Samples\SampleAgreements;
use Tests\Support\Hardware\BuildingNetwork;

/**
 * The samples a reader on a bench needs (docs/design.md ACC-4, ACC-8, D209), as `mh db load-samples` makes
 * them: a reader named Sample reader, which is hardware with the words it shows, whose key holds the
 * access check, made by the sample admin and not expected to call; one sample person in each standing the check answers for a person, each with one code of a
 * known text that resolves to them, and one more code, revoked, that resolves to nobody. Loading them
 * twice makes the set once, each person stays in their standing years on, and the command prints the key
 * and each code with its label, and that anyone who can reach the server can use them, each time. The
 * building's network that lists nothing is set to a development site's, so the bench reader is answered
 * from an address of the containers' network, and a list someone set is kept. A check-in tablet, not set up,
 * waits at the bench's area, and a wall display showing who's here, not set up, at the site.
 */
final class AccessBenchFixtureTest extends PrintedCodesTestCase
{
    /** The standing each sample person is in, by their code; null for none. */
    private const array STANDINGS = [
        AccessBenchFixture::GOOD_STANDING => Standing::Good,
        AccessBenchFixture::IN_GRACE => Standing::Grace,
        AccessBenchFixture::SUSPENDED => Standing::Suspended,
        AccessBenchFixture::NO_MEMBERSHIP => null,
        AccessBenchFixture::NOT_JOINED_YET => Standing::Pending,
        AccessBenchFixture::LAPSED => Standing::Lapsed,
    ];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The class reads its settings from its own, which name no waiver, and a load signs every registration
        // under the waiver: with none, the set's past classes are left with nobody signed up, and a later load
        // of the run, which makes only what is missing, cannot take their attendance.
        $this->settings->set(RegistrationSettings::WAIVER_AGREEMENT, $this->app->make(SampleAgreements::class)->waiver()->public_id);
    }

    public function test_loading_the_samples_twice_makes_the_set_once_and_says_what_there_is_each_time(): void
    {
        [$firstExit, $first] = $this->runCommand('mh:db:load-samples');
        $peopleAfterTheFirst = $this->stored(Person::class)->count();
        [$secondExit, $second] = $this->runCommand('mh:db:load-samples');

        $this->assertSame([0, 0], [$firstExit, $secondExit], $first.$second);
        $sampleAdmin = $this->app->make(SampleAdminFixture::class)->sampleAdmin()->public_id;
        $this->assertSame(1, $this->stored(IntegrationKey::class)->where('name', AccessBenchFixture::KEY_NAME)->where('made_by_person', $sampleAdmin)->whereNull('revoked_at')->count(), 'Other tests of the run make keys of that name; the sample admin makes one.');
        foreach ([...array_keys(AccessBenchFixture::PEOPLE), AccessBenchFixture::REVOKED] as $code) {
            $this->assertSame(1, $this->stored(PrintedCode::class)->where('fingerprint', hash('sha256', $code))->count(), "One code is {$code}.");
        }
        // Other tests of the run make people of any name, so the people are counted, not looked for by name:
        // the next test holds each code to its own person's name.
        $this->assertSame($peopleAfterTheFirst, $this->stored(Person::class)->count(), 'The second load makes nobody.');
        foreach ([$first, $second] as $output) {
            $this->assertSame(1, substr_count($output, AccessBenchFixture::KEY));
            foreach (AccessBenchFixture::PEOPLE as $code => [$name, $standing]) {
                $this->assertSame(1, substr_count($output, AccessBenchFixture::LABEL." for {$name}, {$standing}: {$code}"));
            }
            $this->assertSame(1, substr_count($output, AccessBenchFixture::REVOKED));
            $this->assertSame(1, substr_count($output, 'Anyone who can reach this server can use this key, these codes and these cards, since they are in the repository.'));
        }
    }

    public function test_each_sample_code_resolves_to_a_person_who_stands_as_its_label_says_now_and_years_on(): void
    {
        $this->runCommand('mh:db:load-samples');
        $standings = $this->app->make(MembershipStandings::class);

        foreach ([0, 5 * 365] as $daysOn) {
            $this->travel($daysOn)->days();
            foreach (self::STANDINGS as $code => $standing) {
                $holder = $this->holderOf($code);
                $this->assertNotNull($holder, "{$code} resolves.");
                $person = $this->stored(Person::class)->where('public_id', $holder)->sole();
                $this->assertSame(AccessBenchFixture::PEOPLE[$code][0], $person->display_name);
                $this->assertSame($standing, $standings->personAt($person, now()->toDateTimeImmutable())->standing, AccessBenchFixture::PEOPLE[$code][1]." stands so {$daysOn} days on.");
            }
            $this->assertNull($this->holderOf(AccessBenchFixture::REVOKED), 'The revoked code resolves to nobody.');
            $this->travelBack();
        }
        $revoked = $this->stored(PrintedCode::class)->where('fingerprint', PrintedCodeText::fingerprintOf(AccessBenchFixture::REVOKED))->sole();
        $this->assertSame($this->holderOf(AccessBenchFixture::GOOD_STANDING), $this->stored(Person::class)->whereKey($revoked->person_id)->value('public_id'));
    }

    public function test_the_bench_reader_is_hardware_whose_key_holds_the_check_made_by_the_sample_admin_and_is_not_expected_to_call(): void
    {
        $this->runCommand('mh:db:load-samples');
        $keys = $this->app->make(IntegrationKeyService::class);
        $key = $keys->liveKeyOf(AccessBenchFixture::KEY);

        $this->assertNotNull($key);
        $this->assertSame(AccessBenchFixture::KEY_NAME, $key->name);
        $this->assertNull($key->heartbeat_interval_seconds);
        $this->assertNull($key->expires_at);
        $this->assertSame($this->app->make(SampleAdminFixture::class)->sampleAdmin()->public_id, $key->made_by_person);
        $this->assertSame([Permission::AccessCheckStart], $keys->heldBy($key->publicId()));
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

        $site = $areas->named(AccessBenchFixture::SITE);
        $this->assertNotNull($site);
        $this->assertNull($site->parent_id, 'The site is at the top.');
        $this->assertEquals(AccessBenchFixture::siteAddress(), $site->ownAddress());
        $building = $areas->named(AccessBenchFixture::READER_AREA);
        $this->assertNotNull($building);
        $this->assertSame($site->id, $building->parent_id, 'The building is inside the site.');
        foreach (AccessBenchFixture::PLACES as $name => $inside) {
            $area = $areas->named($name);
            $this->assertNotNull($area, $name);
            $this->assertSame($building->id, $area->parent_id, $name);
            foreach (array_keys($inside) as $room) {
                $this->assertSame($area->id, $areas->named($room)?->parent_id, $room);
            }
        }
        $rooms = array_merge(...array_values(array_map(array_keys(...), AccessBenchFixture::PLACES)));
        $tools = array_merge(...array_values(array_map(static fn (array $inside): array => array_merge([], ...array_values($inside)), AccessBenchFixture::PLACES)));
        $this->assertSame([9, 12], [count(AccessBenchFixture::PLACES) + count($rooms), count($tools)]);
        $page = $this->app->make(Tools::class)->page(new PageRequest(null, 200), $areas->keysWithin([$building->public_id]), null, null);
        $this->assertInstanceOf(Page::class, $page);
        $this->assertSame(count($tools), count($page->items), 'Every sample tool is in an area inside the building.');
        $this->assertSame(4, count($areas->named('Wood room')?->chain()->areas ?? []), 'A room is on the fourth level, the deepest.');
        $this->assertSame($site->id, $areas->named('Wood room')?->chain()->addressHolder()?->id, 'A room takes the site\'s address.');
    }

    public function test_after_the_sample_load_the_bench_readers_key_reads_its_state_from_a_development_sites_network(): void
    {
        BuildingNetwork::set([]);
        $stored = $this->app->make(StoredSettings::class);

        $this->runCommand('mh:db:load-samples');

        $stored->refresh();
        $this->assertSame(AccessBenchFixture::BUILDING_NETWORK, $stored->structured(IntegrationKeySettings::BUILDING_NETWORK_RANGES));
        $this->settings->set(IntegrationKeySettings::BUILDING_NETWORK_RANGES, $stored->structured(IntegrationKeySettings::BUILDING_NETWORK_RANGES));
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1']);
        $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: ['MH-Integration-Key' => AccessBenchFixture::KEY])->assertStatus(200)
            ->assertJsonPath('name', AccessBenchFixture::KEY_NAME)->assertJsonPath('hardware.state', 'online')->assertJsonPath('heartbeatIntervalSeconds', 30);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.5']);
        $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: ['MH-Integration-Key' => AccessBenchFixture::KEY])->assertStatus(403)->assertJsonPath('error.code', 'addressNotAllowed');

        BuildingNetwork::set(['192.0.2.0/24']);
        $this->runCommand('mh:db:load-samples');
        $stored->refresh();
        $this->assertSame(['192.0.2.0/24'], $stored->structured(IntegrationKeySettings::BUILDING_NETWORK_RANGES), 'A list someone set is kept.');
    }
}
