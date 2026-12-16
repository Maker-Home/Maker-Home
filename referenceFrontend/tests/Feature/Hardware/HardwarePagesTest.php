<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\ApiClient\ApiTransport;
use App\Support\Hardware\HardwareKeys;
use App\Support\Hardware\PresenceWords;
use App\Support\Hardware\TabletWords;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\RoutedApiTransport;
use Tests\TestCase;

/**
 * The pages of a browser that is hardware (docs/design.md HW-4, HW-10, HW-13, HW-7), with the client
 * faked: the set-up page checks a pasted key with the key's own read and keeps it where the read names a
 * piece of hardware, keeps the key part of a key sent with the server's address, refuses a key that names
 * no hardware, draws a refusal beside the field with the field empty, and says which hardware an already
 * set-up browser is; the
 * hardware's page goes to the set-up page with no key, and draws a line for a type with no screen here,
 * a reader and a wall display alike, whose program draws its own screen; a wall display whose screen is
 * Sign an agreement is drawn the station's page, and one showing a web page is told there is nothing to show.
 */
final class HardwarePagesTest extends TestCase
{
    /** The hardware's key, as the session keeps it. */
    private const string KEY = 'mhk_theScreensOwnKeyNeverShown0123456789';

    /** The API, scripted by route. */
    private RoutedApiTransport $api;

    /** The moment the test runs at. */
    private CarbonImmutable $now;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::now('UTC')->setTime(14, 5);
        $this->travelTo($this->now);
        $this->api = new RoutedApiTransport;
        $this->api->fallback('GET', '/api/v1/organization', 200, A::organization('UTC'));
        $this->app->instance(ApiTransport::class, $this->api);
    }

    public function test_a_pasted_key_is_checked_and_kept_with_its_hardwares_name_type_and_pace_and_the_browser_goes_to_its_page(): void
    {
        $this->api->respond('GET', '/api/v1/integrationKeys/current', 200, self::current(['type' => 'checkInTablet', 'name' => 'Door tablet']));

        $this->post('/hardware/set-up', ['credential' => '  '.self::KEY.' '])->assertRedirect('/hardware');

        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/integrationKeys/current'));
        $kept = session(HardwareKeys::SESSION);
        $this->assertIsArray($kept);
        $this->assertSame(['key' => self::KEY, 'name' => 'Door tablet', 'type' => 'checkInTablet', 'pace' => 60, 'readAt' => null], $kept);
    }

    public function test_the_key_part_of_a_key_sent_with_the_servers_address_is_kept_and_the_address_is_not(): void
    {
        $this->api->respond('GET', '/api/v1/integrationKeys/current', 200, self::current());

        $this->post('/hardware/set-up', ['credential' => self::KEY.' https://server.example.org'])->assertRedirect('/hardware');

        $this->assertSame(self::KEY, $this->app->make(HardwareKeys::class)->key());
        $this->assertStringNotContainsString('server.example.org', (string) json_encode(session(HardwareKeys::SESSION)));
    }

    public function test_a_key_that_names_no_hardware_is_refused_and_nothing_is_kept(): void
    {
        $this->api->respond('GET', '/api/v1/integrationKeys/current', 200, ['hardware' => null] + self::current());

        $this->post('/hardware/set-up', ['credential' => self::KEY])->assertRedirect('/hardware/set-up');
        $page = $this->get('/hardware/set-up')->assertOk();

        $page->assertSee(e(PresenceWords::NOT_A_DEVICE), false)->assertSee('id="hardwareSetUpKey-error"', false);
        $this->assertNull(session(HardwareKeys::SESSION), 'Nothing is kept.');
        $page->assertDontSee(self::KEY);
    }

    public function test_a_refused_key_is_drawn_beside_the_field_and_the_field_keeps_nothing_sent(): void
    {
        $this->api->respond('GET', '/api/v1/integrationKeys/current', 401, A::refusal('noCredential', 'This key is not one the system takes.'));

        $this->post('/hardware/set-up', ['credential' => self::KEY])->assertRedirect('/hardware/set-up');
        $page = $this->get('/hardware/set-up')->assertOk();

        $page->assertSeeInOrder([PresenceWords::SET_UP_TITLE, 'This key is not one the system takes.', PresenceWords::KEY_LABEL, PresenceWords::KEY_HINT, PresenceWords::SET_UP]);
        $page->assertSee('name="credential"', false)->assertSee('value=""', false)->assertDontSee(self::KEY);
        $page->assertSee('id="scanForm"', false)->assertSee('data-mh-scan-video', false)->assertSee('/assets/portal/scan.js', false);
        $page->assertSee('data-mh-page', false)->assertDontSee('data-mh-menu', false);
        $this->assertNull(session(HardwareKeys::SESSION), 'Nothing is kept.');
        $this->assertStringNotContainsString(self::KEY, (string) json_encode($this->app->make('session.store')->all()), 'The key is not put back.');
    }

    public function test_a_browser_already_set_up_says_as_which_hardware_and_draws_no_form(): void
    {
        $this->withSession([HardwareKeys::SESSION => self::kept()]);

        $page = $this->get('/hardware/set-up')->assertOk();

        $page->assertSee('This browser is already set up as Front screen.');
        $page->assertSee('href="'.route('hardware.show').'"', false)->assertDontSee('name="code"', false);
        $page->assertDontSee(self::KEY);
        $this->assertSame([], $this->api->callsBesideTheOrganization(), 'The page asks the API nothing of its own.');
    }

    public function test_the_hardwares_page_with_no_key_goes_to_the_set_up_page(): void
    {
        $this->get('/hardware')->assertRedirect('/hardware/set-up');

        $this->assertSame([], $this->api->callsBesideTheOrganization());
    }

    public function test_a_type_with_no_screen_says_which_hardware_the_browser_is_and_that_there_is_nothing_to_show(): void
    {
        $this->withSession([HardwareKeys::SESSION => self::kept()]);
        $this->api->respond('GET', '/api/v1/integrationKeys/current', 200, self::current(['type' => 'reader', 'name' => 'Side door']));

        $page = $this->get('/hardware')->assertOk();

        $page->assertSee('This browser is set up as Side door. There is nothing to show here.');
        $page->assertDontSee(PresenceWords::TITLE);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/presences'));
    }

    public function test_a_wall_display_has_no_screen_here_and_says_that_there_is_nothing_to_show(): void
    {
        $this->withSession([HardwareKeys::SESSION => self::kept()]);
        $this->api->respond('GET', '/api/v1/integrationKeys/current', 200, self::current(['screen' => ['layout' => 'whosHere', 'values' => new \stdClass, 'url' => null]]));

        $page = $this->get('/hardware')->assertOk();

        $page->assertSee('This browser is set up as Front screen. There is nothing to show here.');
        $page->assertDontSee(PresenceWords::TITLE)->assertDontSee(self::KEY);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/presences'));
    }

    public function test_a_wall_display_whose_screen_is_sign_an_agreement_goes_to_the_stations_page_and_is_drawn_it_under_the_organizations_logo(): void
    {
        $this->withSession([HardwareKeys::SESSION => self::kept()]);
        $this->api->respond('GET', '/api/v1/organization', 200, A::organization('UTC', A::organizationLogo()));
        $signing = ['etag' => '"rf46075452070f55d19a5ef4a4621c9cc"', 'name' => 'Key of Front screen', 'grantedPermissions' => ['events.signatureRequest.create'], 'heartbeatIntervalSeconds' => 60, 'expiresAt' => null,
            'hardware' => self::hardware(['screen' => ['layout' => 'signAgreement', 'values' => new \stdClass, 'url' => null]])];
        $this->api->fallback('GET', '/api/v1/integrationKeys/current', 200, $signing);

        $this->get('/hardware')->assertRedirect('/hardware/tablet');
        $page = $this->get('/hardware/tablet')->assertOk();

        $page->assertSeeInOrder([TabletWords::SIGN_AN_AGREEMENT, TabletWords::SCAN, TabletWords::SCAN_FIELD]);
        $page->assertSee('action="http://localhost/hardware/tablet/scan"', false)->assertDontSee(self::KEY);
        $page->assertSee('<span class="mh-header__brand" data-testid="organizationName"><img class="mh-header__logo" src="http://localhost/organization/logos/'.A::id('logo').'"', false);
    }

    public function test_a_wall_display_whose_screen_is_a_web_page_says_there_is_nothing_to_show_and_its_stations_page_leads_back(): void
    {
        $this->withSession([HardwareKeys::SESSION => self::kept()]);
        $this->api->fallback('GET', '/api/v1/integrationKeys/current', 200, self::current(['screen' => ['layout' => '', 'values' => new \stdClass, 'url' => 'https://example.org/news']]));

        $this->get('/hardware')->assertOk()->assertSee('This browser is set up as Front screen. There is nothing to show here.');
        $this->get('/hardware/tablet')->assertRedirect('/hardware');
    }

    /**
     * What the session keeps of a browser set up as a wall display.
     *
     * @return array<string, mixed>
     */
    public static function kept(string $key = self::KEY): array
    {
        return ['key' => $key, 'name' => 'Front screen', 'type' => 'wallDisplay', 'pace' => null];
    }

    /**
     * A wall display as the API answers it.
     *
     * @param  array<string, mixed>  $fields  Fields in place of the sample's.
     * @return array<string, mixed>
     */
    public static function hardware(array $fields = []): array
    {
        return $fields + [
            'id' => A::id('frontScreen'),
            'etag' => '"rc763f5dcb898f5387541fc44a685e139"', 'name' => 'Front screen', 'createdAt' => A::MOMENT, 'type' => 'wallDisplay', 'credentialTypes' => ['badge'], 'location' => null, 'area' => null,
            'inService' => true, 'outOfServiceReason' => null, 'state' => 'online', 'lastSeenAt' => A::MOMENT, 'software' => null, 'release' => null, 'releaseNotTaken' => null, 'faults' => [], 'showing' => null, 'faultsReportedAt' => null, 'pointedAt' => null, 'session' => null, 'unlockedUntil' => null, 'unlock' => null, 'unlockedFor' => null, 'cannotUnlockReason' => null, 'settings' => new \stdClass, 'webhookSubscription' => null,
            'screen' => ['layout' => '', 'values' => new \stdClass, 'url' => null], 'key' => null, 'addedBy' => null,
        ];
    }

    /**
     * The hardware's read of itself, as the API answers it.
     *
     * @param  array<string, mixed>  $hardware  Fields of the hardware in place of the sample's.
     * @return array<string, mixed>
     */
    public static function current(array $hardware = []): array
    {
        return ['etag' => '"rf46075452070f55d19a5ef4a4621c9cc"', 'name' => 'Key of Front screen', 'grantedPermissions' => ['access.presence.view'], 'heartbeatIntervalSeconds' => 60, 'expiresAt' => null, 'hardware' => self::hardware($hardware)];
    }

    /**
     * One person on the roster, as the API answers them, with no photo shown.
     *
     * @param  string  $name  Their name, shortened as a reader shows it.
     * @param  ?string  $person  The word their id is made from, where the caller may see people.
     * @param  string  $area  The word of the id of the area at the top they are in.
     * @param  string  $areaName  Its name.
     * @return array<string, mixed>
     */
    public static function presence(string $name, ?string $person = null, string $area = 'main', string $areaName = 'Main building'): array
    {
        return ['etag' => '"r304540e2747850c279da70ffeb09fca3"', 'name' => $name, 'area' => ['id' => A::id($area), 'etag' => '"re873c79c7c1c278fd225ca8e043f53a9"', 'name' => $areaName], 'lastCheckAt' => CarbonImmutable::now('UTC')->setTime(13, 40)->format('Y-m-d\TH:i:s\Z'), 'personId' => $person === null ? null : A::id($person), 'photoUrl' => null];
    }
}
