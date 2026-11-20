<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\ApiClient\ApiTransport;
use App\Support\Hardware\HardwareKeys;
use App\Support\Hardware\PresenceWords;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\RoutedApiTransport;
use Tests\TestCase;

/**
 * The pages of a browser that is hardware (docs/design.md HW-4, HW-10, HW-13, HW-7), with the client
 * faked: the set-up page puts what was typed into the code's one form before it calls, draws a refusal
 * beside the field with the field empty, and says which hardware an already set-up browser is; the
 * hardware's page goes to the set-up page with no key, and draws a line for a type with no screen here,
 * a reader and a wall display alike, whose program draws its own screen.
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

    public function test_the_code_is_put_into_its_one_form_before_it_is_handed_in(): void
    {
        foreach (['ab2c 3def-4ghj' => 'mhs_AB2C3DEF4GHJ', ' MHS_ab2c-3def-4ghj ' => 'mhs_AB2C3DEF4GHJ', 'mhs_AB2C3DEF4GHJ' => 'mhs_AB2C3DEF4GHJ'] as $typed => $sent) {
            $this->api->forgetAnswers();
            $this->api->answer('POST', '/api/v1/hardwareKeys', 201, self::handedOut(self::KEY));

            $this->post('/hardware/setUp', ['code' => $typed])->assertRedirect('/hardware');

            $last = array_last($this->api->callsTo('POST', '/api/v1/hardwareKeys'));
            $this->assertNotNull($last);
            $this->assertSame(['code' => $sent], $last['body'], "{$typed} is handed in as {$sent}.");
            $this->assertArrayNotHasKey('Idempotency-Key', $last['headers'], 'The operation takes no idempotency key.');
        }
    }

    public function test_a_refused_code_is_drawn_beside_the_field_and_the_field_keeps_nothing_typed(): void
    {
        $this->api->answer('POST', '/api/v1/hardwareKeys', 404, A::refusal('notFound', 'That set-up code is not one we know, or it has ended. Ask for a new one on the Hardware page.'));

        $this->post('/hardware/setUp', ['code' => 'ab2c3def4ghj'])->assertRedirect('/hardware/setUp');
        $page = $this->get('/hardware/setUp')->assertOk();

        $page->assertSeeInOrder([PresenceWords::SET_UP_TITLE, 'That set-up code is not one we know, or it has ended.', PresenceWords::CODE_LABEL, PresenceWords::CODE_HINT, PresenceWords::SET_UP]);
        $page->assertSee('name="code"', false)->assertSee('value=""', false)->assertDontSee('ab2c3def4ghj')->assertDontSee('AB2C3DEF4GHJ');
        $page->assertSee('data-mh-page', false)->assertDontSee('data-mh-menu', false);
        $this->assertNull(session(HardwareKeys::SESSION), 'Nothing is kept.');
        $this->assertStringNotContainsString('AB2C3DEF4GHJ', (string) json_encode($this->app->make('session.store')->all()), 'The code is not put back.');
    }

    public function test_a_browser_already_set_up_says_as_which_hardware_and_draws_no_form(): void
    {
        $this->withSession([HardwareKeys::SESSION => self::kept()]);

        $page = $this->get('/hardware/setUp')->assertOk();

        $page->assertSee('This browser is already set up as Front screen.');
        $page->assertSee('href="'.route('hardware.show').'"', false)->assertDontSee('name="code"', false);
        $page->assertDontSee(self::KEY);
        $this->assertSame([], $this->api->callsBesideTheOrganization(), 'The page asks the API nothing of its own.');
    }

    public function test_the_hardwares_page_with_no_key_goes_to_the_set_up_page(): void
    {
        $this->get('/hardware')->assertRedirect('/hardware/setUp');

        $this->assertSame([], $this->api->callsBesideTheOrganization());
    }

    public function test_a_type_with_no_screen_says_which_hardware_the_browser_is_and_that_there_is_nothing_to_show(): void
    {
        $this->withSession([HardwareKeys::SESSION => self::kept()]);
        $this->api->answer('GET', '/api/v1/integrationKeys/current', 200, self::current(['type' => 'reader', 'name' => 'Side door']));

        $page = $this->get('/hardware')->assertOk();

        $page->assertSee('This browser is set up as Side door. There is nothing to show here.');
        $page->assertDontSee(PresenceWords::TITLE);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/presences'));
    }

    public function test_a_wall_display_has_no_screen_here_and_says_that_there_is_nothing_to_show(): void
    {
        $this->withSession([HardwareKeys::SESSION => self::kept()]);
        $this->api->answer('GET', '/api/v1/integrationKeys/current', 200, self::current(['screen' => ['layout' => 'whosHere', 'values' => new \stdClass]]));

        $page = $this->get('/hardware')->assertOk();

        $page->assertSee('This browser is set up as Front screen. There is nothing to show here.');
        $page->assertDontSee(PresenceWords::TITLE)->assertDontSee(self::KEY);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/presences'));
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
            'inService' => true, 'outOfServiceReason' => null, 'state' => 'online', 'setUpExpiresAt' => null, 'lastSeenAt' => A::MOMENT, 'software' => null, 'pointedAt' => null, 'session' => null,
            'screen' => ['layout' => '', 'values' => new \stdClass], 'demonstration' => null, 'key' => null, 'addedBy' => null,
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
        return ['etag' => '"rf46075452070f55d19a5ef4a4621c9cc"', 'name' => 'Key of Front screen', 'permissionsHeld' => ['access.presence.view'], 'heartbeatIntervalSeconds' => 60, 'expiresAt' => null, 'hardware' => self::hardware($hardware)];
    }

    /**
     * The set-up's answer.
     *
     * @param  string  $key  The key it hands out.
     * @return array<string, mixed>
     */
    public static function handedOut(string $key): array
    {
        return ['key' => $key, 'etag' => '"rbc1c5fbd675bc42ed31cf9b91dcf10e5"', 'hardware' => self::hardware()];
    }

    /**
     * One person on the roster, as the API answers them.
     *
     * @param  string  $name  Their name, shortened as a reader shows it.
     * @param  ?string  $person  The word their id is made from, where the caller may see people.
     * @param  string  $area  The word of the id of the area at the top they are in.
     * @param  string  $areaName  Its name.
     * @return array<string, mixed>
     */
    public static function presence(string $name, ?string $person = null, string $area = 'main', string $areaName = 'Main building'): array
    {
        return ['etag' => '"r304540e2747850c279da70ffeb09fca3"', 'name' => $name, 'area' => ['id' => A::id($area), 'etag' => '"re873c79c7c1c278fd225ca8e043f53a9"', 'name' => $areaName], 'lastCheckAt' => CarbonImmutable::now('UTC')->setTime(13, 40)->format('Y-m-d\TH:i:s\Z'), 'personId' => $person === null ? null : A::id($person)];
    }
}
