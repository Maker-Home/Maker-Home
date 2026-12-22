<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\HardwareType;
use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Hardware\AddHardware;
use App\Http\Controllers\Admin\Hardware\ListHardware;
use App\Http\Controllers\Admin\Hardware\ShowHardware;
use App\Http\Middleware\RespondToModal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\OrganizationTime;
use App\Services\Admin\Reauthentications;
use App\Support\Admin\HardwareSettingFields;
use App\Support\Admin\HardwareWords;
use App\Support\Kit\NoPermission;
use Carbon\CarbonImmutable;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The Hardware page (docs/design.md D38, R586, R519, R576, INT-14, ACC-24, HW-4), with the client faked: each
 * piece with its type, the types of credential it reads, its location, its status in plain words and when it was last seen, its key
 * with the networks it may be used from, its version and its screen; Set up offered
 * only for a piece that holds no working key, sending its type's preset and its id to makeIntegrationKey
 * and showing the key once with its QR code and the server's address, and drawn disabled without the
 * permission to make keys and while the building network is empty; Replace key showing the new key once;
 * Revoke key's box reading the key for its tag; a new piece made on its page, through the dialog that
 * confirms it is you, leading to its page, its Screen and Settings set once it is made, and the types ticked
 * sent only where they were changed; retiring; plain HTTP for legacy hardware, a red banner while
 * it is on for whoever may read settings and a red status on each legacy piece for everyone, a legacy piece's
 * page with no Screen and the ticks of access cards alone, and a new piece's page fitting the legacy reader; the page drawn with no part that reads itself again; the entry of the Access group; and the
 * Readers page gone. A system admin and an area's steward each see what the server answers them. A
 * viewer is drawn every change disabled, and the page drawn with its view permission alone leaves out no
 * control. Each press but Set up and Replace key, and each modal of the page, acts in place: its answer
 * redraws the list, with its sentence as the notice, and a refused press on a row is said as the notice,
 * with the piece's name.
 */
final class HardwareScreensTest extends AdminScreenTestCase
{
    /** The version tag a form here is drawn with and sends back. */
    private const string TAG = '"r5d0e9f1a2b3c4d5e6f708192a3b4c5d6"';

    /** A QR picture as the API answers one, in the shape the server draws. */
    private const string IMAGE = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 29 29" role="img" aria-label="A key to hold up to the scanner"><rect width="29" height="29" fill="#fff"/><path d="M4 4h7v7h-7z" fill="#000"/></svg>';

    /** A key as the API hands one out, shown once. */
    private const string KEY = 'mhk_pubnewkey_theSecretPartOfTheKeyShownOnce0123';

    /** The server's address as the API answers it beside a key. */
    private const string SERVER = 'https://server.example.org';

    /** The moment the test runs at, which every moment of its answers is built from. */
    private CarbonImmutable $now;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::now('UTC')->startOfMinute();
        $this->travelTo($this->now);
        $this->api->fallback('GET', '/api/v1/hardwareReleases', 200, A::list([]));
    }

    public function test_a_system_admin_sees_every_piece_as_it_stands_and_is_offered_what_the_server_takes(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.installRelease', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete', 'system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $this->api->respond('GET', '/api/v1/hardware', 200, A::list($this->pieces()));

        $page = $this->get('/admin/hardware');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Hardware');
        $this->assertSame(['limit' => '200'], $this->api->callsTo('GET', '/api/v1/hardware')[0]['query']);
        $page->assertSee('Everything attached or placed here: readers, tablets, stations and screens.');
        $page->assertSeeInOrder(['Name', 'Type', 'Reads', 'Location', 'Status', 'Key', 'Version', 'Screen']);
        $page->assertDontSee('Says it is')->assertDontSee('Nothing yet')->assertDontSee('Its own words')->assertDontSee('Heartbeat')->assertDontSee('Where')
            ->assertDontSee('Overdue')->assertDontSee('Cut off')->assertDontSee('heard')->assertDontSee('Change what it shows')->assertDontSee('set-up code');
        $page->assertSeeInOrder(['Front door', 'Reader', 'Badge, Session pass', 'None', 'Online', 'Last seen 8 seconds ago', 'Front door reader', 'Building network', 'makerhome-reader 1.4.0', 'welcome']);
        $page->assertSee('href="http://localhost/admin/keys/'.A::id('frontKey').'" data-testid="hardwareKeyName"', false);
        $page->assertSeeInOrder(['Laser 1', 'Offline', 'Last seen 6 minutes ago', 'Set up', 'Unknown']);
        $page->assertSeeInOrder(['Mill', 'Online', 'Never seen', 'Unknown']);
        $page->assertSeeInOrder(['New reader', 'Not set up', 'None', 'Set up']);
        $page->assertSeeInOrder(['Old door', 'Revoked', 'Last seen 2 hours ago', 'Unknown', 'Default', 'Set up']);
        $page->assertSeeInOrder(['Gone reader', 'Deleted']);
        $page->assertSee('<div id="hardwareList" data-mh-part>', false)->assertDontSee('data-mh-read-again', false);
        $page->assertSee('href="http://localhost/admin/hardware/new"', false)->assertSee('New hardware');
        $page->assertDontSee('not built yet');
        $html = (string) $page->getContent();
        $this->assertSame(6, substr_count($html, 'data-testid="hardwareName"'), 'Each piece\'s name leads to its page.');
        foreach (['editHardware', 'setUpHardware', 'replaceHardwareKey', 'revokeHardwareKey', 'retireHardware', 'updateHardware'] as $act) {
            $this->assertStringNotContainsString('data-testid="'.$act.'"', $html, 'A row holds no act: '.$act.' is on the piece\'s page.');
        }
        foreach ($this->pieces() as $piece) {
            $more = InPlace::part((string) $this->piecePage($piece)->getContent(), ShowHardware::HEAD);
            $keyed = in_array($piece['state'], ['online', 'offline'], true);
            $this->assertSame(in_array($piece['state'], ['notSetUp', 'revoked'], true), str_contains($more, 'data-testid="setUpHardware"'), 'Set up is offered for a piece not set up or revoked alone.');
            $this->assertSame($keyed, str_contains($more, 'data-testid="replaceHardwareKey"'), 'Replace key is offered for a piece online or offline alone.');
            $this->assertSame($keyed, str_contains($more, 'data-testid="revokeHardwareKey"'), 'Revoke key is offered for a piece online or offline alone.');
            $this->assertSame($piece['state'] !== 'retired', str_contains($more, 'data-testid="retireHardware"'), 'A retired piece is offered nothing.');
        }
        $this->assertSame(1, substr_count($html, 'class="badge me-1 bg-warning"'), 'The offline piece alone has the dot of offline.');
        $page->assertDontSee('/admin/readers', false);
    }

    public function test_an_area_steward_sees_what_the_server_answers_them_and_a_viewer_is_drawn_every_change_disabled(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view']);
        $this->api->respond('GET', '/api/v1/hardware', 200, A::list([$this->piece('front', 'Front door')]));

        $page = $this->get('/admin/hardware');

        self::assertAdminPage($page);
        $page->assertSee('Front door')->assertDontSee('Laser 1');
        PlaceScreensTest::assertDrawnDisabled($page, 'addHardware');
        $page->assertDontSee('href="http://localhost/admin/hardware/new"', false);
        $piece = $this->piecePage($this->pieces()[0]);
        foreach (['save', 'retireHardware'] as $testid) {
            PlaceScreensTest::assertDrawnDisabled($piece, $testid);
        }
        self::assertDisabledWith($piece, 'replaceHardwareKey', ShowHardware::MANAGE_KEYS_NOT_GRANTED);
        self::assertDisabledWith($piece, 'revokeHardwareKey', ShowHardware::MANAGE_KEYS_NOT_GRANTED);
        $piece->assertDontSee('data-testid="setUpHardware"', false);
    }

    public function test_a_piece_whose_door_is_kept_unlocked_says_until_when_and_a_locked_one_says_nothing(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view']);
        $until = $this->now->setTime(21, 15);
        $this->api->respond('GET', '/api/v1/hardware', 200, A::list([
            ['unlockedUntil' => $until->format('Y-m-d\TH:i:s\Z')] + $this->piece('front', 'Front door'),
            $this->piece('mill', 'Mill'),
        ]));

        $html = (string) $this->get('/admin/hardware')->assertOk()->getContent();

        $this->assertStringContainsString('<span class="badge bg-warning-lt" data-testid="hardwareUnlocked">Unlocked until 9:15 PM</span>', $html);
        $this->assertSame(1, substr_count($html, 'data-testid="hardwareUnlocked"'), 'A piece whose unlockedUntil is null says nothing of it.');
    }

    public function test_the_hardware_page_and_each_pieces_page_drawn_with_the_view_permission_alone_leave_out_no_control(): void
    {
        $this->assertControlsDisabledNotLeftOut('/admin/hardware', [PermissionKey::AccessHardwareView, PermissionKey::AccessHardwareReleaseView], function (): void {
            $this->api->respond('GET', '/api/v1/hardware', 200, A::list($this->pieces()));
            $this->api->fallback('GET', '/api/v1/settings/'.ShowHardware::BUILDING_NETWORK, 200, self::buildingNetwork(['192.0.2.0/24']));
            // The banner and Plain HTTP setting are the setting's, read only for a person who may read settings, as a field they may not see is left out whole; Plain HTTP setting drawn disabled is held by its own test.
            $this->api->fallback('GET', '/api/v1/settings/'.HardwareWords::PLAIN_HTTP_SETTING, 200, self::plainHttp(false));
        });
        foreach ($this->pieces() as $piece) {
            $this->assertControlsDisabledNotLeftOut('/admin/hardware/'.$piece['id'], [PermissionKey::AccessHardwareView, PermissionKey::AccessHardwareReleaseView], function () use ($piece): void {
                $this->api->respond('GET', '/api/v1/hardware/'.$piece['id'], 200, $piece);
                $this->api->fallback('GET', '/api/v1/tools', 200, A::list([]));
                $this->api->fallback('GET', '/api/v1/areas', 200, A::list([]));
                $this->api->fallback('GET', '/api/v1/settings/'.ShowHardware::BUILDING_NETWORK, 200, self::buildingNetwork(['192.0.2.0/24']));
                $this->api->fallback('GET', '/api/v1/accessRecords', 200, A::list([]));
                $this->api->fallback('GET', '/api/v1/webhookDeliveries', 200, A::list([]));
            }, ['discard', 'discardItem']);
        }
    }

    public function test_an_admin_who_may_not_see_hardware_is_not_offered_the_page_and_is_shown_the_refusal(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->respond('GET', '/api/v1/hardware', 403, A::refusal('permissionMissing', 'You may not see the hardware.', permission: 'access.hardware.view'));

        $page = $this->get('/admin/hardware');

        self::assertAdminPage($page, 403);
        self::assertMenuDisables($page, 'Hardware');
        $page->assertSee('You may not see the hardware.');
    }

    public function test_the_readers_page_is_gone(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'system.integrationKey.view']);

        $this->get('/admin/readers')->assertNotFound();
        $this->get('/admin/readers/'.A::id('front'))->assertNotFound();
        // A form sent to an address that names nothing is answered as one to any such address.
        $nothing = $this->put('/admin/nothingHere/'.A::id('front'))->getStatusCode();
        $this->put('/admin/readers/'.A::id('front'))->assertStatus($nothing);
    }

    public function test_a_new_reader_asks_for_the_reauthentication_and_leads_to_its_page(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.installRelease', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $this->choices();
        $form = $this->get('/admin/hardware/new');
        self::assertAdminPage($form);
        $form->assertSeeInOrder(['<label class="form-label" for="hardwareLocation">Location</label>', 'None', 'Main building', 'Wood shop', 'Laser engraver', 'Spare saw', 'The area it is in, or the tool it is on.'], false);
        $form->assertSee('Laser engraver (tool)</option>', false)->assertSee('Wood shop</option>', false)->assertDontSee('Wood shop (tool)', false);
        $form->assertDontSee('Where it is');
        $form->assertSee("\u{00A0}\u{00A0}\u{00A0}Wood shop", false)->assertSee("\u{00A0}\u{00A0}\u{00A0}\u{00A0}\u{00A0}\u{00A0}Laser engraver", false)->assertDontSee('Old shop');
        $form->assertSee('value="tool:'.A::id('laser').'"', false)->assertSee('value="area:'.A::id('wood').'"', false);
        $form->assertDontSee('name="areaId"', false)->assertDontSee('<optgroup', false);
        $form->assertSee('value="reader" required checked', false)->assertSee('name="idempotencyKey"', false);
        $form->assertSee('action="http://localhost/admin/hardware" data-mh-page data-testid="hardwareForm"', false)->assertDontSee('data-mh-shown-once', false)->assertDontSee('set-up code');
        $form->assertSee('<legend class="form-label required">Type</legend>', false);
        $form->assertSeeInOrder(['<legend class="form-label">Reads</legend>', 'value="badge" checked', 'Badge', 'value="sessionPass" checked', 'Session pass', 'value="accessCard"', 'Access card'], false);
        $form->assertDontSee('value="accessCard" checked', false);
        preg_match('/name="idempotencyKey" value="([0-9a-f]{32})"/', (string) $form->getContent(), $key);

        $response = $this->sendThroughReauthentication('POST', '/api/v1/hardware', 201, $this->piece('new', 'Laser 2', 'notSetUp'), '/admin/hardware/new', 'POST', '/admin/hardware', ['name' => 'Laser 2', 'type' => 'reader', 'credentialTypes' => ['badge', 'accessCard'], 'idempotencyKey' => $key[1] ?? ''], 'addHardware', []);

        $response->assertRedirect('/admin/hardware/'.A::id('new'))->assertSessionMissing(AdminFeedback::DONE);
        $sent = $this->api->callsTo('POST', '/api/v1/hardware')[1];
        $this->assertSame(['name' => 'Laser 2', 'type' => 'reader', 'credentialTypes' => ['badge', 'accessCard']], $sent['body'], 'The types ticked are sent, in the order of the list.');
        $this->assertSame($key[1] ?? null, $sent['headers']['Idempotency-Key'] ?? null);
    }

    public function test_a_new_piece_asks_its_screen_and_its_types_settings_and_create_sets_them_once_made(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.edit']);
        $this->choices();

        $html = (string) $this->get('/admin/hardware/new')->assertOk()->getContent();
        $this->assertStringContainsString('data-testid="newHardwareScreen"', $html, 'A reader names its screen and its lines.');
        $this->assertStringContainsString('data-testid="newHardwareSettingslegacyReader"', $html, 'A legacy reader\'s settings, shown while it is chosen.');
        $this->assertMatchesRegularExpression('#data-testid="newHardwareSettingslegacyReader"[^>]*hidden#', $html, 'Hidden while a reader is chosen.');

        $this->api->respond('POST', '/api/v1/hardware', 201, $this->legacy());
        $this->api->respond('PUT', '/api/v1/hardware/'.A::id('side').'/settings', 200, $this->legacy());
        $this->from('/admin/hardware/new')->post('/admin/hardware', ['name' => 'Side door', 'type' => 'legacyReader', 'idempotencyKey' => str_repeat('a', 32), 'drawnScreen' => '{"layout":"","values":[],"url":null}',
            'drawnSettings' => HardwareSettingFields::drawn(HardwareSettingFields::defaults(HardwareType::LegacyReader)), 'drawnType' => 'legacyReader',
            'settings' => [...HardwareSettingFields::defaults(HardwareType::LegacyReader), 'openSeconds' => '8']])
            ->assertRedirect('/admin/hardware/'.A::id('side'));

        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/hardware/'.A::id('side').'/screen'), 'A screen left as drawn is not sent.');
        $set = $this->api->callsTo('PUT', '/api/v1/hardware/'.A::id('side').'/settings');
        $this->assertCount(1, $set);
        $this->assertSame(8, ((array) ($set[0]['body']['settings'] ?? []))['openSeconds'] ?? null);
    }

    public function test_with_script_off_show_draws_the_new_page_again_for_the_type_chosen_with_what_was_typed_and_adds_nothing(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.edit']);
        $this->choices();
        $this->assertStringContainsString('name="'.AddHardware::SHOW_TYPE.'"', (string) $this->get('/admin/hardware/new')->assertOk()->getContent(), 'With script off the type is shown by a press.');

        $this->from('/admin/hardware/new')->post('/admin/hardware', ['name' => 'Side door', 'type' => 'cameraBarcodeReader', AddHardware::SHOW_TYPE => '1', 'idempotencyKey' => str_repeat('a', 32),
            'drawnType' => 'reader', 'settings' => ['password' => 'kept nowhere']])->assertRedirect('/admin/hardware/new');
        $this->choices();
        $html = (string) $this->get('/admin/hardware/new')->assertOk()->getContent();

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/hardware'), 'Nothing is added.');
        $this->assertStringContainsString('value="Side door"', $html, 'What was typed is kept.');
        $this->assertDoesNotMatchRegularExpression('#data-testid="newHardwareSettingscameraBarcodeReader"[^>]*(hidden|disabled)#', $html, 'The type chosen draws its settings.');
        $this->assertMatchesRegularExpression('#data-testid="newHardwareSettingslegacyReader"[^>]*hidden#', $html);
        $this->assertStringNotContainsString('kept nowhere', $html, 'A secret typed is never kept.');
    }

    public function test_add_hardware_left_with_its_starting_ticks_sends_no_types_so_the_server_starts_its_own(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.installRelease', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);
        $this->api->respond('POST', '/api/v1/hardware', 201, $this->piece('new', 'Laser 3', 'notSetUp'));

        $this->from('/admin/hardware/new')->post('/admin/hardware', ['name' => 'Laser 3', 'type' => 'reader', 'credentialTypes' => ['sessionPass', 'badge'], 'idempotencyKey' => str_repeat('a', 32)])->assertRedirect('/admin/hardware/'.A::id('new'));

        $this->assertSame(['name' => 'Laser 3', 'type' => 'reader'], $this->api->callsTo('POST', '/api/v1/hardware')[0]['body'], 'Ticks left as drawn are not sent, in any order.');
    }

    public function test_an_unknown_type_is_refused_before_the_api_is_asked(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.installRelease', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);

        $this->choices();
        $this->assertBackWithRefusal($this->from('/admin/hardware/new')->post('/admin/hardware', ['name' => 'Lamp', 'type' => 'lamp']), '/admin/hardware/new', 'Choose what type of hardware it is.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/hardware'));
    }

    public function test_set_up_sends_the_types_preset_and_the_pieces_id_and_shows_the_key_once_with_its_qr_code_and_the_servers_address(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.installRelease', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $id = A::id('old');
        $this->api->respond('GET', '/api/v1/hardware/'.$id, 200, $this->piece('old', 'Old door', 'revoked'));

        $response = $this->sendThroughReauthentication('POST', '/api/v1/integrationKeys', 201, $this->made('old', 'Old door'), '/admin/hardware/'.$id, 'POST', '/admin/hardware/'.$id.'/key', [], 'makeIntegrationKey', []);

        $response->assertStatus(201)->assertSee('<title>Set up Old door', false)->assertSee('>Set up Old door</h1>', false);
        $response->assertSee('value="'.self::KEY.'" readonly', false)->assertSee('value="'.self::SERVER.'" readonly', false)->assertSee('Server address');
        $response->assertSee('src="data:image/svg+xml;base64,'.base64_encode(self::IMAGE).'"', false)->assertSee('class="mh-set-up-qr"', false)->assertSee('data-testid="wifiName"', false)->assertSee('/assets/wifiCode.js', false);
        $response->assertSee(e(HardwareWords::keyWay('reader')), false)->assertSee('It is shown this once and never again.');
        $response->assertDontSee('data-testid="serverCertificateFingerprint"', false)->assertDontSee('Server certificate fingerprint');
        $this->assertSame(1, preg_match('#data-mh-wifi data-testid="wifi">(.*?)Back to the hardware#s', (string) $response->getContent(), $wifi));
        $this->assertStringNotContainsString('name=', $wifi[1] ?? '', 'The Wi-Fi fields belong to no form, so nothing typed is sent.');
        $this->assertStringNotContainsString('<form', $wifi[1] ?? '');
        $response->assertSee('href="http://localhost/admin/hardware/'.$id.'">Back to the hardware', false);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame([
            'name' => 'Old door', 'permissions' => ['access.access.check', 'access.toolSession.end'], 'heartbeatIntervalSeconds' => 120, 'hardwareId' => $id, 'allowedNetworks' => ['buildingNetwork' => true, 'ranges' => []],
        ], $this->api->callsTo('POST', '/api/v1/integrationKeys')[1]['body'], 'The preset of its type, its name and its id are sent.');
        $this->assertArrayNotHasKey('Idempotency-Key', $this->api->callsTo('POST', '/api/v1/integrationKeys')[1]['headers'], 'A kept answer would keep the key.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/specification'), 'The preset is the client\'s, and the contract is not read.');
        $kept = (string) json_encode($this->app->make('session.store')->all());
        $this->assertStringContainsString('_token', $kept, 'The session read is the request\'s own.');
        $this->assertStringNotContainsString(self::KEY, $kept, 'The session holds neither the key nor its picture.');
        $this->assertStringNotContainsString(base64_encode(self::IMAGE), $kept);
    }

    public function test_a_key_with_the_servers_certificate_fingerprint_shows_it_says_the_device_pins_it_and_the_wifi_redraw_carries_it(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'system.integrationKey.view', 'system.integrationKey.replace']);
        $fingerprint = str_repeat('0123456789abcdef', 4);
        foreach (['reader' => true, 'cameraBarcodeReader' => false] as $type => $scanned) {
            $made = $this->made('front', 'Front door');
            $made['integrationKey']['hardware']['type'] = $type;
            $made['serverCertificateFingerprint'] = $fingerprint;
            $this->api->respond('POST', '/api/v1/integrationKeys/'.A::id($type.'Key').'/replace', 201, $made);

            $response = $this->from('/admin/hardware')->post('/admin/hardware/'.A::id('front').'/keys/'.A::id($type.'Key').'/replacements')->assertStatus(201);

            $page = HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
            $field = $page->querySelector('[data-testid="serverCertificateFingerprint"]');
            $this->assertSame([$fingerprint, true], [$field?->getAttribute('value'), $field?->hasAttribute('readonly')], "{$type}: the fingerprint is shown, to read.");
            $this->assertSame('Server certificate fingerprint', trim((string) $page->querySelector('label[for="serverCertificateFingerprint"]')?->textContent));
            $this->assertSame('The device pins this certificate. Scanning the code, or typing the line, carries it.', trim((string) $page->querySelector('#serverCertificateFingerprintHint')?->textContent));
            $this->assertSame(HardwareWords::keyWay($type, true), trim((string) $page->querySelector('[data-testid="keyWay"]')?->textContent), "{$type}: the way in names the fingerprint.");
            $this->assertStringContainsString('fingerprint', HardwareWords::keyWay($type, true));
            $this->assertSame($scanned, $page->querySelector('[data-testid="wifi"]') !== null);
        }
        $script = (string) file_get_contents(public_path('assets/wifiCode.js'));
        $this->assertStringContainsString("document.getElementById('serverCertificateFingerprint')", $script, 'The redraw reads the fingerprint the page shows.');
        $this->assertStringContainsString("key.value + ' ' + address.value + (fingerprint === null ? '' : ' ' + fingerprint.value)", $script, 'The redrawn code holds the key, the address and the fingerprint, each after one space, before the Wi-Fi code.');
    }

    public function test_set_up_of_a_type_whose_key_is_sent_asks_its_address_sends_it_and_says_whether_it_was_taken_with_no_qr_code(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.edit', 'system.integrationKey.create', 'system.integrationKey.replace']);
        $legacy = $this->legacy();
        $page = (string) $this->piecePage(['state' => 'notSetUp'] + $legacy)->getContent();
        $this->assertStringContainsString('data-testid="setUpSendTo"', $page, 'Set up asks the address.');
        $this->assertStringContainsString('>Send</button>', $page);

        $this->api->respond('GET', '/api/v1/hardware/'.$legacy['id'], 200, ['state' => 'notSetUp'] + $legacy);
        $made = ['send' => ['taken' => true, 'reason' => null, 'message' => null]] + $this->made('side', 'Side door');
        $made['integrationKey']['hardware']['type'] = 'legacyReader';
        $response = $this->sendThroughReauthentication('POST', '/api/v1/integrationKeys', 201, $made, '/admin/hardware/'.$legacy['id'], 'POST', '/admin/hardware/'.$legacy['id'].'/key', ['sendTo' => '192.0.2.20'], 'makeIntegrationKey', []);

        $response->assertStatus(201)->assertSee('The key was sent, and the reader took it.')->assertSee('value="'.self::KEY.'" readonly', false);
        $response->assertDontSee('data-testid="keyQr"', false)->assertDontSee('data-testid="wifi"', false)->assertDontSee('/assets/wifiCode.js', false);
        $this->assertSame('192.0.2.20', $this->api->callsTo('POST', '/api/v1/integrationKeys')[1]['body']['sendTo'] ?? null, 'The address typed is sent.');
    }

    public function test_set_up_of_a_scanned_type_asks_no_address_and_of_a_sent_one_an_address_is_asked_before_any_key_is_made(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.edit', 'system.integrationKey.create', 'system.integrationKey.replace']);
        $page = (string) $this->piecePage($this->piece('new', 'New reader', 'notSetUp'))->getContent();
        $this->assertStringContainsString('data-testid="setUpHardware"', $page);
        $this->assertStringNotContainsString('data-testid="setUpSendTo"', $page, 'A reader scans its key, so no address is asked.');

        $legacy = $this->legacy();
        $this->api->respond('GET', '/api/v1/hardware/'.$legacy['id'], 200, ['state' => 'notSetUp'] + $legacy);
        $this->from('/admin/hardware/'.$legacy['id'])->post('/admin/hardware/'.$legacy['id'].'/key', ['sendTo' => ' '])->assertRedirect('/admin/hardware/'.$legacy['id']);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/integrationKeys'), 'No key is made that would never be sent.');
    }

    public function test_replace_key_of_a_sent_type_asks_its_address_and_sends_it(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.edit', 'system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.replace']);
        $key = ['id' => A::id('sideKey'), 'etag' => '"r6a1f0c3e9b2d4a5f60718293a4b5c6d7"', 'publicId' => 'pubside', 'name' => 'Side door', 'allowedNetworks' => ['buildingNetwork' => true, 'ranges' => []]];
        $page = (string) $this->piecePage(['key' => $key] + $this->legacy())->getContent();
        $this->assertStringContainsString('data-testid="replaceSendTo"', $page);

        $made = ['send' => ['taken' => true, 'reason' => null, 'message' => null]] + $this->made('side', 'Side door');
        $made['integrationKey']['hardware']['type'] = 'legacyReader';
        $this->api->respond('POST', '/api/v1/integrationKeys/'.A::id('sideKey').'/replace', 201, $made);
        $this->from('/admin/hardware/'.A::id('side'))->post('/admin/hardware/'.A::id('side').'/keys/'.A::id('sideKey').'/replacements', ['sendTo' => '192.0.2.20'])->assertStatus(201)->assertSee('The key was sent, and the reader took it.')->assertDontSee('data-testid="keyQr"', false);
        $this->assertSame(['sendTo' => '192.0.2.20'], $this->api->callsTo('POST', '/api/v1/integrationKeys/'.A::id('sideKey').'/replace')[0]['body']);
    }

    public function test_a_key_the_piece_did_not_take_is_said_in_the_servers_words(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.edit', 'system.integrationKey.create', 'system.integrationKey.replace']);
        $legacy = $this->legacy();
        $made = $this->made('side', 'Side door');
        $made['integrationKey']['hardware']['type'] = 'legacyReader';
        $this->api->respond('GET', '/api/v1/hardware/'.$legacy['id'], 200, ['state' => 'notSetUp'] + $legacy);
        $this->api->respond('POST', '/api/v1/integrationKeys', 201, ['send' => ['taken' => false, 'reason' => 'pastFirstHour', 'message' => 'The reader is past its first hour. Switch it off and on, then send again.']] + $made);
        $this->from('/admin/hardware/'.$legacy['id'])->post('/admin/hardware/'.$legacy['id'].'/key', ['sendTo' => '192.0.2.20'])->assertStatus(201)
            ->assertSee('The reader is past its first hour. Switch it off and on, then send again.')->assertDontSee('data-testid="keyQr"', false);
    }

    /**
     * Each refusal of an address the server gives before a key is made, in its own words.
     *
     * @return array<string, array{0: string}>
     */
    public static function addressRefusals(): array
    {
        return [
            'not an IP address' => ['That isn\'t an IP address. Type one like 192.0.2.25.'],
            'outside the building\'s network' => ['That address isn\'t on the building\'s network.'],
            'plain HTTP off' => ['Turn on plain HTTP for legacy hardware in Settings first.'],
            'no server address' => ['Set the server\'s address for legacy hardware in Settings first.'],
            'past its first hour' => ['The reader is past its first hour. Restart it, or switch it off and on, then send again.'],
            'no answer' => ['No reader answered at that address. Check the address and that it is switched on.'],
        ];
    }

    #[DataProvider('addressRefusals')]
    public function test_a_refused_address_is_said_beside_its_field_in_the_set_up_box_opened_again(string $said): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.edit', 'system.integrationKey.create', 'system.integrationKey.replace']);
        $legacy = ['state' => 'notSetUp'] + $this->legacy();
        $this->api->respond('GET', '/api/v1/hardware/'.$legacy['id'], 200, $legacy);
        $this->api->respond('POST', '/api/v1/integrationKeys', 400, A::refusal('invalidArgument', 'Some fields aren\'t valid. Check them and try again.', ['sendTo' => $said]));
        $this->from('/admin/hardware/'.$legacy['id'])->post('/admin/hardware/'.$legacy['id'].'/key', ['sendTo' => '192.0.2.20'])->assertRedirect('/admin/hardware/'.$legacy['id']);

        $page = HTMLDocument::createFromString((string) $this->piecePage($legacy)->getContent(), LIBXML_NOERROR);
        $this->assertTrue($page->querySelector('details#setUpHardware')?->hasAttribute('open'), 'The box opens again.');
        $this->assertSame($said, trim($page->querySelector('#setUpHardware [id$="-error"]')->textContent ?? ''), 'The words stand beside "Its address".');
    }

    public function test_replace_key_with_no_address_typed_makes_no_key_and_says_so_beside_the_field(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.edit', 'system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.replace']);
        $key = ['id' => A::id('sideKey'), 'etag' => '"r6a1f0c3e9b2d4a5f60718293a4b5c6d7"', 'publicId' => 'pubside', 'name' => 'Side door', 'allowedNetworks' => ['buildingNetwork' => true, 'ranges' => []]];
        $this->from('/admin/hardware/'.A::id('side'))->post('/admin/hardware/'.A::id('side').'/keys/'.A::id('sideKey').'/replacements', ['sendTo' => ' '])->assertRedirect('/admin/hardware/'.A::id('side'));
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/integrationKeys/'.A::id('sideKey').'/replace'), 'No key is made that would never be sent.');

        $page = HTMLDocument::createFromString((string) $this->piecePage(['key' => $key] + $this->legacy())->getContent(), LIBXML_NOERROR);
        $this->assertTrue($page->querySelector('details#replaceHardwareKey')?->hasAttribute('open'), 'The box opens again.');
        $this->assertSame('Type the reader\'s address.', trim($page->querySelector('#replaceHardwareKey [id$="-error"]')->textContent ?? ''));
    }

    public function test_set_up_taken_by_another_key_is_said_as_the_pieces_pages_notice(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.installRelease', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $id = A::id('new');
        $this->api->respond('GET', '/api/v1/hardware/'.$id, 200, $this->piece('new', 'New reader', 'notSetUp'));
        $this->api->respond('POST', '/api/v1/integrationKeys', 409, A::refusal('takenByAnother', 'This hardware already holds a working key. Replace or revoke that key instead.', ['hardwareId' => 'This hardware already holds a working key. Replace or revoke that key instead.']));

        $this->from('/admin/hardware/'.$id)->post('/admin/hardware/'.$id.'/key')->assertRedirect('/admin/hardware/'.$id);
        $page = (string) $this->piecePage($this->piece('new', 'New reader', 'notSetUp'))->getContent();

        $this->assertMatchesRegularExpression('#data-code="takenByAnother" data-mh-notice\s*>.*?This hardware already holds a working key\. Replace or revoke that key instead\.#s', $page);
        $this->assertStringNotContainsString('already holds a working key', InPlace::part($page, ShowHardware::FORM_PART), 'Nothing of it is drawn in the form.');
        $this->assertStringNotContainsString('mhk_', $page);
    }

    public function test_set_up_is_drawn_disabled_while_the_building_network_is_empty(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.installRelease', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace', 'system.setting.view']);
        $this->api->respond('GET', '/api/v1/settings/'.ShowHardware::BUILDING_NETWORK, 200, self::buildingNetwork([]));

        $page = $this->piecePage($this->piece('new', 'New reader', 'notSetUp'));

        self::assertDisabledWith($page, 'setUpHardware', ShowHardware::NO_BUILDING_NETWORK);

        $this->api->forgetResponses();
        $this->api->fallback('GET', '/api/v1/hardwareReleases', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/settings/'.ShowHardware::BUILDING_NETWORK, 200, self::buildingNetwork(['192.0.2.0/24']));
        $this->assertMatchesRegularExpression('#action="http://localhost/admin/hardware/'.A::id('new').'/key" data-mh-page#', (string) $this->piecePage($this->piece('new', 'New reader', 'notSetUp'))->getContent(), 'Set up is offered once the building network is set.');
    }

    public function test_set_up_is_drawn_disabled_without_the_permission_to_make_keys_and_the_setting_is_not_read_without_the_permission_to_read_it(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.installRelease', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);
        self::assertDisabledWith($this->piecePage($this->piece('new', 'New reader', 'notSetUp')), 'setUpHardware', ShowHardware::MAKE_KEYS_NOT_GRANTED);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/settings/'.ShowHardware::BUILDING_NETWORK));
    }

    /**
     * Each type whose key is shown, with what its key page draws: whether a QR code and Wi-Fi, and the command that takes the key, if any (HW-4).
     *
     * @return array<string, array{0: string, 1: bool, 2: ?string}>
     */
    public static function shownKeyWays(): array
    {
        return [
            'reader' => ['reader', true, null],
            'checkInTablet' => ['checkInTablet', true, null],
            'wallDisplay' => ['wallDisplay', true, HardwareWords::WALL_DISPLAY_SET_UP],
            'cameraBarcodeReader' => ['cameraBarcodeReader', false, 'sudo -iu makerhome /opt/makerhome/referenceRTSPBarcodeReader/bin/rtspBarcodeReader -setUp'],
        ];
    }

    #[DataProvider('shownKeyWays')]
    public function test_the_key_page_says_each_types_own_way_in(string $type, bool $scanned, ?string $command): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'system.integrationKey.view', 'system.integrationKey.replace']);
        $made = $this->made('front', 'Front door');
        $made['integrationKey']['hardware']['type'] = $type;
        $this->api->respond('POST', '/api/v1/integrationKeys/'.A::id('frontKey').'/replace', 201, $made);

        $response = $this->from('/admin/hardware')->post('/admin/hardware/'.A::id('front').'/keys/'.A::id('frontKey').'/replacements')->assertStatus(201);

        $page = HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
        $this->assertSame(HardwareWords::keyWay($type), trim((string) $page->querySelector('[data-testid="keyWay"]')?->textContent), 'The page says how this type takes its key.');
        $this->assertNotSame(HardwareWords::KEY_WAY, HardwareWords::keyWay($type), 'Each type has words of its own.');
        $this->assertSame([$scanned, $scanned], [$page->querySelector('[data-testid="keyQr"]') !== null, $page->querySelector('[data-testid="wifi"]') !== null], 'A QR code and Wi-Fi only where the key is scanned.');
        $this->assertSame($command, $page->querySelector('[data-testid="setUpCommand"]')?->getAttribute('value'), 'The command that takes the key, where one does.');
        $this->assertSame([self::KEY, self::SERVER], [$page->querySelector('[data-testid="shownKey"]')?->getAttribute('value'), $page->querySelector('[data-testid="serverUrl"]')?->getAttribute('value')], 'The key and the server\'s address to type after it.');
    }

    public function test_replace_key_shows_the_new_key_once_headed_set_up_again(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.installRelease', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete', 'system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $this->api->respond('POST', '/api/v1/integrationKeys/'.A::id('frontKey').'/replace', 201, $this->made('front', 'Front door'));

        $response = $this->from('/admin/hardware')->post('/admin/hardware/'.A::id('front').'/keys/'.A::id('frontKey').'/replacements');

        $response->assertStatus(201)->assertSee('>Set up Front door again</h1>', false)->assertSee('value="'.self::KEY.'" readonly', false)->assertSee('value="'.self::SERVER.'" readonly', false);
        $response->assertSee('src="data:image/svg+xml;base64,'.base64_encode(self::IMAGE).'"', false);
        $this->assertArrayNotHasKey('Idempotency-Key', $this->api->callsTo('POST', '/api/v1/integrationKeys/'.A::id('frontKey').'/replace')[0]['headers']);
        $response->assertSee('Don&#039;t reload this page: that can replace the key again, and this one would stop working.</div>', false);
        $response->assertSee('href="http://localhost/admin/hardware/'.A::id('front').'">Back to the hardware', false);
        $this->assertMatchesRegularExpression('#action="http://localhost/admin/hardware/'.A::id('front').'/keys/'.A::id('frontKey').'/replacements" data-mh-page#', (string) $this->piecePage($this->pieces()[0])->getContent(), 'Replace key shows its key once, on a page, and names no part.');
    }

    public function test_revoke_keys_box_reads_the_key_for_its_tag_and_its_save_redraws_the_pieces_page_revoked(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.installRelease', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete', 'system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $front = A::id('front');
        $key = A::id('frontKey');
        $this->api->respond('GET', '/api/v1/integrationKeys/'.$key, 200, ['etag' => '"r00000000000000000000000000000abc"', 'hardware' => $this->keyHardware('front', 'Front door')] + A::integrationKey('frontKey', 'Front door reader', ['access.access.check', 'access.toolSession.end']));

        $box = $this->get('/admin/hardware/'.$front.'/keys/'.$key.'/revoke')->assertOk();

        $box->assertSee('Revoke Front door&#039;s key?', false)->assertSee('It stops working at once.');
        $box->assertSee('<input type="hidden" name="etag" value="'.e('"r00000000000000000000000000000abc"').'">', false)->assertSee('name="_method" value="DELETE"', false);
        $this->api->respond('DELETE', '/api/v1/integrationKeys/'.$key, 200, ['hardware' => $this->keyHardware('front', 'Front door')] + A::integrationKey('frontKey', 'Front door reader', ['access.access.check', 'access.toolSession.end'], revokedAt: A::MOMENT));

        $this->call('DELETE', '/admin/hardware/'.$front.'/keys/'.$key, ['etag' => '"r00000000000000000000000000000abc"'], [], [], InPlace::fromModal('http://localhost/admin/hardware/'.$front))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost/admin/hardware/'.$front);
        $this->api->respond('GET', '/api/v1/hardware/'.$front, 200, $this->piece('front', 'Front door', 'revoked'));
        $page = $this->get('/admin/hardware/'.$front, InPlace::read(ShowHardware::DETAILS))->assertOk();

        $this->assertSame('"r00000000000000000000000000000abc"', $this->api->callsTo('DELETE', '/api/v1/integrationKeys/'.$key)[0]['headers']['If-Match'] ?? null);
        $page->assertDontSee('data-testid="done"', false);
        $head = InPlace::part((string) $page->getContent(), ShowHardware::HEAD);
        $this->assertStringContainsString('data-testid="setUpHardware"', $head, 'A piece revoked is offered Set up again.');
        $this->assertStringNotContainsString('data-testid="revokeHardwareKey"', $head);
    }

    public function test_revoke_key_sent_with_a_stale_tag_draws_the_box_again_with_the_refusal(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.installRelease', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete', 'system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $front = A::id('front');
        $key = A::id('frontKey');
        $drawn = '"r00000000000000000000000000000abc"';
        $this->api->respond('GET', '/api/v1/integrationKeys/'.$key, 200, ['etag' => $drawn, 'hardware' => $this->keyHardware('front', 'Front door')] + A::integrationKey('frontKey', 'Front door reader', ['access.access.check', 'access.toolSession.end']));
        $this->api->respond('DELETE', '/api/v1/integrationKeys/'.$key, 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->respond('GET', '/api/v1/integrationKeys/'.$key, 200, ['etag' => '"r0000000000000000000000000000beef"', 'hardware' => $this->keyHardware('front', 'Front door')] + A::integrationKey('frontKey', 'Front door reader', ['access.access.check', 'access.toolSession.end']));

        $this->get('/admin/hardware/'.$front.'/keys/'.$key.'/revoke')->assertOk();
        $this->call('DELETE', '/admin/hardware/'.$front.'/keys/'.$key, ['etag' => $drawn], [], [], InPlace::fromModal('http://localhost/admin/hardware'))
            ->assertRedirect('http://localhost/admin/hardware/'.$front.'/keys/'.$key.'/revoke');

        $this->assertSame($drawn, $this->api->callsTo('DELETE', '/api/v1/integrationKeys/'.$key)[0]['headers']['If-Match'] ?? null);
        $box = $this->get('/admin/hardware/'.$front.'/keys/'.$key.'/revoke')->assertOk();
        $box->assertSeeInOrder(['Revoke Front door&#039;s key?', 'data-mh-modal-refusal', 'Someone changed this since you opened it. Open it again and make your change there.'], false);
        $box->assertSee('name="_method" value="DELETE"', false);
    }

    public function test_retiring_says_what_was_done(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.installRelease', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);
        $id = A::id('front');
        $this->api->respond('DELETE', '/api/v1/hardware/'.$id, 200, $this->piece('front', 'Front door', 'retired'));

        $this->from('/admin/hardware/'.$id)->delete('/admin/hardware/'.$id, ['etag' => self::TAG])->assertRedirect('/admin/hardware/'.$id)->assertSessionMissing(AdminFeedback::DONE);
    }

    public function test_the_screen_column_says_a_wall_displays_layout_in_words_and_none_for_an_empty_one(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view']);
        $this->api->respond('GET', '/api/v1/hardware', 200, A::list([
            $this->wallDisplay('whosHere'),
            ['id' => A::id('hall'), 'name' => 'Hall display'] + $this->wallDisplay('upcomingSessions'),
            ['id' => A::id('spare'), 'name' => 'Spare display'] + $this->wallDisplay(''),
            $this->piece('mill', 'Mill'),
        ]));

        $list = InPlace::part((string) $this->get('/admin/hardware')->assertOk()->getContent(), ListHardware::LIST);

        foreach (["Who's here", 'Upcoming sessions', 'None', 'Default'] as $words) {
            $this->assertStringContainsString('data-testid="hardwareScreen" data-label="Screen">'.$words.'</td>', $list);
        }
    }

    public function test_a_set_up_pieces_row_names_its_key_with_a_link_and_its_networks(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'system.integrationKey.view']);
        $shown = $this->pieces()[0]['key'];
        $this->assertIsArray($shown);
        $own = ['id' => A::id('laser'), 'name' => 'Laser 1', 'key' => ['id' => A::id('laserKey'), 'name' => 'Laser 1 reader', 'allowedNetworks' => ['buildingNetwork' => true, 'ranges' => ['198.51.100.0/24']]] + $shown] + $this->piece('laser', 'Laser 1');
        $anywhere = ['id' => A::id('mill'), 'name' => 'Mill', 'key' => ['id' => A::id('millKey'), 'name' => 'Mill reader', 'allowedNetworks' => null] + $shown] + $this->piece('mill', 'Mill');
        $this->api->respond('GET', '/api/v1/hardware', 200, A::list([$this->pieces()[0], $own, $anywhere, $this->piece('new', 'New reader', 'notSetUp')]));

        $list = InPlace::part((string) $this->get('/admin/hardware')->assertOk()->getContent(), ListHardware::LIST);

        $this->assertStringContainsString('<a href="http://localhost/admin/keys/'.A::id('frontKey').'" data-testid="hardwareKeyName">Front door reader</a>', $list);
        $this->assertStringContainsString('data-testid="hardwareKeyNetworks">Building network</div>', $list);
        $this->assertStringContainsString('data-testid="hardwareKeyNetworks">Building network, 198.51.100.0/24</div>', $list);
        $this->assertStringContainsString('<a href="http://localhost/admin/keys/'.A::id('millKey').'" data-testid="hardwareKeyName">Mill reader</a>', $list);
        $this->assertStringContainsString('data-testid="hardwareKeyNetworks">Any network</div>', $list);
        $this->assertMatchesRegularExpression('#data-testid="hardwareKey" data-label="Key">\s*None\s*</td>#', $list, 'A piece not set up has no key.');
    }

    public function test_replace_key_and_revoke_key_are_drawn_disabled_without_the_permission_to_manage_keys(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.installRelease', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete', 'system.integrationKey.view']);
        $page = $this->piecePage($this->pieces()[0]);

        self::assertDisabledWith($page, 'replaceHardwareKey', ShowHardware::MANAGE_KEYS_NOT_GRANTED);
        self::assertDisabledWith($page, 'revokeHardwareKey', ShowHardware::MANAGE_KEYS_NOT_GRANTED);
    }

    public function test_delete_in_place_through_the_dialog_is_carried_out_once_and_a_refusal_after_it_is_said_as_the_notice(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.installRelease', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());
        $this->api->respond('POST', '/api/v1/frontendReauthentications/'.A::id('reauthentication').'/answers', 204, null);

        $page = $this->retireThroughTheDialog($this->piece('front', 'Front door'), 200, $this->piece('front', 'Front door', 'retired'));
        $this->assertStringNotContainsString('data-testid="done"', $page);

        $page = $this->retireThroughTheDialog($this->piece('laser', 'Laser 1'), 404, A::refusal('notFound', 'This hardware is in use. Try again when it is idle.'));
        $this->assertMatchesRegularExpression('#data-mh-notice\s*>.*?This hardware is in use\. Try again when it is idle\.#s', $page, 'A refusal after the dialog is said as the notice.');
        $this->assertStringNotContainsString('This hardware is in use.', InPlace::part($page, ShowHardware::FORM_PART));
    }

    public function test_delete_in_place_redraws_the_pieces_page_without_its_acts_and_says_so(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.installRelease', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);
        $id = A::id('front');
        $this->api->respond('DELETE', '/api/v1/hardware/'.$id, 200, $this->piece('front', 'Front door', 'retired'));

        $page = $this->pressInPlace('DELETE', '/admin/hardware/'.$id, $this->piece('front', 'Front door', 'retired'), 'Front door was deleted. It works no more.');

        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/hardware/'.$id));
        $this->assertSame(self::TAG, $this->api->callsTo('DELETE', '/api/v1/hardware/'.$id)[0]['headers']['If-Match'] ?? null);
        $this->assertStringNotContainsString('data-testid="retireHardware"', $page, 'A piece deleted offers nothing more.');
        $this->assertStringNotContainsString('data-testid="save"', InPlace::part($page, ShowHardware::HEAD), 'Nor a Save.');
    }

    public function test_a_refused_act_is_said_as_the_pieces_pages_notice_and_not_drawn_in_its_form(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.installRelease', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);
        $front = A::id('front');
        $presses = [
            ['DELETE', '/api/v1/hardware/'.$front, '/admin/hardware/'.$front, $this->piece('front', 'Front door')],
        ];
        foreach ($presses as [$method, $api, $path, $piece]) {
            $this->api->respond($method, $api, 404, A::refusal('notFound', 'This hardware is in use. Try again when it is idle.'));
            $page = 'http://localhost/admin/hardware/'.$piece['id'];

            $this->call('DELETE', $path, ['etag' => self::TAG], [], [], InPlace::pressed(ShowHardware::DETAILS, $page))->assertRedirect($page);
            $this->api->respond('GET', '/api/v1/hardware/'.$piece['id'], 200, $piece);
            $html = (string) $this->get($page, InPlace::read(ShowHardware::DETAILS))->assertOk()->getContent();

            $this->assertMatchesRegularExpression('#role="alert" data-testid="refusal" data-code="notFound" data-mh-notice\s*>.*?This hardware is in use\. Try again when it is idle\.#s', $html, 'It is said as the notice.');
            $this->assertStringNotContainsString('This hardware is in use.', InPlace::part($html, ShowHardware::FORM_PART), 'Nothing of it is drawn in the form.');
            $this->assertSame(1, substr_count($html, 'This hardware is in use.'));
        }
    }

    public function test_each_act_of_a_pieces_page_names_its_head_and_form_and_add_hardware_names_the_list(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.installRelease', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete', 'system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $id = A::id('front');
        $this->api->respond('GET', '/api/v1/hardware', 200, A::list($this->pieces()));
        $list = (string) $this->get('/admin/hardware')->assertOk()->getContent();
        $this->assertStringContainsString('href="http://localhost/admin/hardware/new" data-testid="addHardware"', $list, 'New hardware leads to the new piece\'s page.');

        $head = InPlace::part((string) $this->piecePage($this->pieces()[0])->getContent(), ShowHardware::HEAD);

        $this->assertStringContainsString('href="http://localhost/admin/hardware/'.$id.'/keys/'.A::id('frontKey').'/revoke" data-mh-modal="" data-mh-target="'.ShowHardware::DETAILS.'"', $head, 'Revoke key opens its box and redraws the page.');
        $this->assertMatchesRegularExpression('#action="http://localhost/admin/hardware/'.$id.'" data-mh-target="'.ShowHardware::DETAILS.'"#', $head, 'Delete keeps its "are you sure", and names the head and the form.');
        $this->assertMatchesRegularExpression('#action="http://localhost/admin/hardware/'.A::id('new').'/key" data-mh-page#', (string) $this->piecePage($this->piece('new', 'New reader', 'notSetUp'))->getContent(), 'Set up shows its key once, on a page, and names no part.');
    }

    public function test_the_reads_column_says_each_type_the_server_answers_in_words_in_its_order(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view']);
        $this->api->respond('GET', '/api/v1/hardware', 200, A::list([['credentialTypes' => ['badge', 'sessionPass', 'accessCard']] + $this->piece('front', 'Front door'), ['credentialTypes' => ['accessCard']] + $this->piece('mill', 'Mill')]));

        $list = InPlace::part((string) $this->get('/admin/hardware')->assertOk()->getContent(), ListHardware::LIST);

        $this->assertStringContainsString('data-testid="hardwareReads" data-label="Reads">Badge, Session pass, Access card</td>', $list);
        $this->assertStringContainsString('data-testid="hardwareReads" data-label="Reads">Access card</td>', $list);
    }

    public function test_the_releases_card_stands_under_the_list_with_add_release_in_its_head_and_each_release_with_delete(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.installRelease', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);
        $this->api->respond('GET', '/api/v1/hardware', 200, A::list($this->pieces()));
        $this->api->respond('GET', '/api/v1/hardwareReleases', 200, A::list([$this->release('r5', '0.5.0', inUse: true), ['uploadedBy' => null, 'uploadedByIntegrationKey' => ['id' => A::id('uploadKey'), 'etag' => '"rbc340385f069c26e1886149cbee53685"', 'name' => 'Sample Upload Key']] + $this->release('r4', '0.4.0')]));

        $page = (string) $this->get('/admin/hardware')->assertOk()->getContent();

        $this->assertLessThan(strpos($page, 'id="'.ListHardware::RELEASES.'"'), strpos($page, 'id="'.ListHardware::LIST.'"'), 'The card stands under the list.');
        $card = InPlace::part($page, ListHardware::RELEASES);
        $this->assertStringContainsString('href="http://localhost/admin/hardware/releases/new" data-mh-modal="" data-mh-target="'.ListHardware::RELEASE_PARTS.'" data-testid="addRelease">Add release</a>', $card);
        $this->assertStringNotContainsString('data-testid="uploadRelease"', $card, 'No form stands open on the card.');
        $html = (string) $this->get('/admin/hardware/releases/new')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<form class="mh-modal__form" method="post" action="http://localhost/admin/hardware/releases" enctype="multipart/form-data" data-mh-file-not-arrived="[^"]+" data-testid="uploadRelease">#', $html);
        $form = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $this->assertSame(['reader'], array_map(static fn (Element $option): string => $option->getAttribute('value') ?? '', iterator_to_array($form->querySelectorAll('#releaseType option'))), 'Type offers only the types that take releases.');
        $this->assertSame('file', $form->querySelector('#releaseFile')?->getAttribute('type'));
        $this->assertSame('0.4.0', $form->querySelector('#releaseVersion')?->getAttribute('placeholder'));
        $this->assertStringContainsString('A corrected program takes a new version.', $html);
        $this->assertSame(['Type', 'File', 'Version'], array_map(static fn (Element $label): string => trim($label->textContent ?? ''), iterator_to_array($form->querySelectorAll('form[data-testid="uploadRelease"] label'))));
        $this->assertStringContainsString('data-mh-modal-body', $html, 'The form is a form\'s own page, which Add release opens in the modal.');
        $this->assertMatchesRegularExpression('#<button type="submit" class="btn btn-primary">Upload</button>#', $html);
        $this->assertSeeInOrderIn($card, ['Version', 'Type', 'Size', 'Uploaded', 'Uploaded by', '0.5.0', 'Installed', 'Reader', '4.2 MB', app(OrganizationTime::class)->show(new \DateTimeImmutable($this->at('-2 days'))), 'Sample Admin', 'Delete release 0.5.0?', '0.4.0', 'Reader', 'Sample Upload Key', 'Delete release 0.4.0?']);
        $this->assertSame(1, substr_count($card, 'Installed'), 'Only the release a reader runs is marked.');
        $this->assertMatchesRegularExpression('#<form class="mh-modal__form" method="post" action="http://localhost/admin/hardware/releases/'.A::id('r4').'" data-mh-target="'.ListHardware::RELEASE_PARTS.'"\s*>#', $card, 'Delete asks its question and redraws the card, the list and the head.');
    }

    public function test_with_no_release_the_card_says_so_update_all_is_disabled_until_one_reader_runs_one_and_update_until_one_is_uploaded(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.installRelease', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);
        $this->api->respond('GET', '/api/v1/hardware', 200, A::list($this->pieces()));

        $page = $this->get('/admin/hardware')->assertOk();

        $this->assertStringContainsString('No releases yet.', InPlace::part((string) $page->getContent(), ListHardware::RELEASES));
        self::assertDisabledWith($page, 'updateAll', ListHardware::UPDATE_ONE_FIRST);
        self::assertDisabledWith($this->piecePage($this->pieces()[0]), 'updateHardware', ShowHardware::UPLOAD_FIRST);
        $this->api->respond('GET', '/api/v1/hardwareReleases', 200, A::list([$this->release('r5', '0.5.0')]));

        $uploaded = (string) $this->get('/admin/hardware')->assertOk()->getContent();

        InPlace::assertDisabledIn(InPlace::part($uploaded, ListHardware::HEAD), 'updateAll', ListHardware::UPDATE_ONE_FIRST);
        foreach ($this->pieces() as $piece) {
            $this->api->respond('GET', '/api/v1/hardwareReleases', 200, A::list([$this->release('r5', '0.5.0')]));
            $more = InPlace::part((string) $this->piecePage($piece)->getContent(), ShowHardware::HEAD);
            $this->assertSame(in_array($piece['state'], ['online', 'offline'], true), str_contains($more, 'href="http://localhost/admin/hardware/'.$piece['id'].'/release" data-mh-modal="" data-mh-target="'.ShowHardware::DETAILS.'" data-testid="updateHardware"'),
                'Install update opens its form, once a release of its type is on file, for a reader that holds a working key alone.');
        }
    }

    public function test_upload_sends_the_program_as_the_body_at_its_type_and_version_and_redraws_the_card_in_place(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.installRelease', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);
        $bytes = "\x7fELF\x02\x01\x01program";
        $this->api->respond('PUT', '/api/v1/hardwareTypes/reader/releases/0.5.0', 200, $this->release('r5', '0.5.0'));

        $this->call('POST', '/admin/hardware/releases', ['type' => 'reader', 'version' => '0.5.0'], [], ['program' => UploadedFile::fake()->createWithContent('makerhome-reader', $bytes)], InPlace::fromModal('http://localhost/admin/hardware'))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost/admin/hardware');

        $sent = $this->api->callsTo('PUT', '/api/v1/hardwareTypes/reader/releases/0.5.0');
        $this->assertCount(1, $sent);
        $this->assertSame($bytes, $sent[0]['body'], 'The program is the body of the call, as it came.');
        $this->assertSame('application/octet-stream', $sent[0]['headers']['Content-Type'] ?? null);
        $this->api->respond('GET', '/api/v1/hardware', 200, A::list($this->pieces()));
        $this->api->respond('GET', '/api/v1/hardwareReleases', 200, A::list([$this->release('r5', '0.5.0')]));
        $after = $this->get('/admin/hardware', InPlace::read(ListHardware::RELEASE_PARTS))->assertOk();
        $after->assertDontSee('data-testid="done"', false);
        $parts = InPlace::parts((string) $after->getContent(), ListHardware::RELEASE_PARTS);
        $this->assertStringContainsString('0.5.0', $parts[ListHardware::RELEASES]);
    }

    public function test_a_refused_upload_is_drawn_again_in_the_form_with_its_type_and_version_kept_and_one_with_no_file_sends_nothing(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.installRelease', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);
        $this->api->respond('PUT', '/api/v1/hardwareTypes/reader/releases/0.5.0', 422, A::refusal('fileRefused', 'That file is not a program this hardware runs.'));
        $this->api->respond('GET', '/api/v1/hardware', 200, A::list($this->pieces()));

        $this->call('POST', '/admin/hardware/releases', ['type' => 'reader', 'version' => '0.5.0'], [], ['program' => UploadedFile::fake()->createWithContent('notes.txt', 'not a program')], InPlace::fromModal('http://localhost/admin/hardware'))
            ->assertRedirect('/admin/hardware/releases/new');
        $form = (string) $this->get('/admin/hardware/releases/new')->assertOk()->getContent();

        $this->assertStringContainsString('That file is not a program this hardware runs.', $form);
        $this->assertStringContainsString('value="0.5.0"', $form, 'The version typed is put back.');
        $this->post('/admin/hardware/releases', ['type' => 'reader', 'version' => '0.6.0'])->assertRedirect('/admin/hardware/releases/new');
        $this->assertStringContainsString('Choose the program to upload.', (string) $this->get('/admin/hardware/releases/new')->getContent());
        $this->assertCount(1, $this->api->callsTo('PUT', '/api/v1/hardwareTypes/reader/releases/0.6.0') + $this->api->callsTo('PUT', '/api/v1/hardwareTypes/reader/releases/0.5.0'), 'Nothing is sent without a file.');
    }

    public function test_delete_is_sent_behind_its_question_and_a_release_a_reader_runs_is_refused_in_the_card_in_the_servers_words(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.installRelease', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);
        $path = '/api/v1/hardwareReleases/'.A::id('r5');
        $this->api->respond('DELETE', $path, 422, A::refusal('stillInUse', 'A reader runs this release. Update it to another first.'));
        $this->api->respond('DELETE', $path, 204, null);
        $this->api->respond('GET', '/api/v1/hardwareReleases', 200, A::list([$this->release('r5', '0.5.0', inUse: true)]));
        $this->api->respond('GET', '/api/v1/hardware', 200, A::list($this->pieces()));

        $this->call('DELETE', '/admin/hardware/releases/'.A::id('r5'), [], [], [], InPlace::pressed(ListHardware::RELEASE_PARTS, 'http://localhost/admin/hardware'))->assertRedirect('/admin/hardware');
        $card = InPlace::part((string) $this->get('/admin/hardware', InPlace::read(ListHardware::RELEASE_PARTS))->assertOk()->getContent(), ListHardware::RELEASES);
        $this->assertStringContainsString('A reader runs this release. Update it to another first.', $card);

        $this->call('DELETE', '/admin/hardware/releases/'.A::id('r5'), [], [], [], InPlace::pressed(ListHardware::RELEASE_PARTS, 'http://localhost/admin/hardware'))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost/admin/hardware');
        $this->assertCount(2, $this->api->callsTo('DELETE', $path));
        $this->assertNull(session(AdminFeedback::DONE));
    }

    public function test_update_offers_the_releases_of_its_type_the_highest_chosen_marks_going_back_and_sends_the_version_it_showed(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.installRelease', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);
        $id = A::id('front');
        $this->api->respond('GET', '/api/v1/hardware/'.$id, 200, $this->stating('front', 'Front door', '0.5.0'));
        $this->api->respond('GET', '/api/v1/hardwareReleases', 200, A::list([$this->release('r4', '0.4.0'), $this->release('r6', '0.6.0'), $this->release('r5', '0.5.0', inUse: true)]));

        $form = $this->get('/admin/hardware/'.$id.'/release')->assertOk();

        $this->assertSame(['type' => 'reader', 'limit' => '200'], $this->api->callsTo('GET', '/api/v1/hardwareReleases')[0]['query'], 'It reads the releases of its type.');
        $form->assertSee('Install update on Front door')->assertSee('It runs 0.5.0 now.')->assertSee('<label class="form-label" for="updateVersion">Version</label>', false);
        $form->assertSeeInOrder(['<option value="'.A::id('r6').'" selected>0.6.0</option>', '0.5.0 (it runs this now)', '0.4.0 (goes back from 0.5.0)'], false);
        $form->assertSee('<input type="hidden" name="softwareVersion" value="0.5.0">', false)->assertSee('>Install</button>', false)->assertSee('Cancel');
        $this->api->respond('POST', '/api/v1/hardware/'.$id.'/installRelease', 200, ['release' => ['version' => '0.6.0', 'orderedAt' => $this->at('-0 seconds')]] + $this->stating('front', 'Front door', '0.5.0'));

        $this->call('PUT', '/admin/hardware/'.$id.'/release', ['releaseId' => A::id('r6'), 'softwareVersion' => '0.5.0', 'etag' => self::TAG], [], [], InPlace::fromModal('http://localhost/admin/hardware/'.$id))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost/admin/hardware/'.$id);

        $sent = $this->api->callsTo('POST', '/api/v1/hardware/'.$id.'/installRelease');
        $this->assertSame(['releaseId' => A::id('r6'), 'softwareVersion' => '0.5.0'], $sent[0]['body']);
        $this->assertSame(self::TAG, $sent[0]['headers']['If-Match'] ?? null);
        $this->assertSame('Update ordered', session(AdminFeedback::DONE));
    }

    public function test_an_update_refused_as_changed_since_is_drawn_again_with_the_version_the_piece_states_now(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.installRelease', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);
        $id = A::id('front');
        $this->api->respond('POST', '/api/v1/hardware/'.$id.'/installRelease', 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->respond('GET', '/api/v1/hardware/'.$id, 200, $this->stating('front', 'Front door', '0.6.0'));
        $this->api->respond('GET', '/api/v1/hardwareReleases', 200, A::list([$this->release('r6', '0.6.0'), $this->release('r5', '0.5.0')]));

        $this->call('PUT', '/admin/hardware/'.$id.'/release', ['releaseId' => A::id('r5'), 'softwareVersion' => '0.4.0', 'etag' => self::TAG], [], [], InPlace::fromModal('http://localhost/admin/hardware'))
            ->assertRedirect('http://localhost/admin/hardware/'.$id.'/release');
        $form = $this->get('/admin/hardware/'.$id.'/release')->assertOk();

        $form->assertSeeInOrder(['Install update on Front door', 'It runs 0.6.0 now.', 'data-mh-modal-refusal', 'Someone changed this since you opened it.'], false);
        $form->assertSee('<option value="'.A::id('r5').'" selected>0.5.0 (goes back from 0.6.0)</option>', false)->assertSee('name="softwareVersion" value="0.6.0"', false);
    }

    public function test_update_all_offers_only_a_release_some_reader_runs_the_highest_chosen(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.installRelease', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);
        $this->api->respond('GET', '/api/v1/hardware', 200, A::list([$this->stating('front', 'Front door', '0.4.0'), ['lastSeenAt' => $this->at('-25 hours')] + $this->stating('stale', 'Shed door', '0.4.0', 'offline')]));
        $this->api->respond('GET', '/api/v1/hardwareReleases', 200, A::list([$this->release('r6', '0.6.0'), $this->release('r4', '0.4.0', inUse: true), $this->release('r5', '0.5.0', inUse: true)]));

        $page = (string) $this->get('/admin/hardware')->assertOk()->getContent();
        $this->assertStringContainsString('href="http://localhost/admin/hardware/updates" data-mh-modal="" data-mh-target="'.ListHardware::ORDER_PARTS.'" data-testid="updateAll"', InPlace::part($page, ListHardware::HEAD));
        $this->assertLessThan(strpos($page, 'data-testid="addHardware"'), strpos($page, 'data-testid="updateAll"'), 'Update all stands beside New hardware, which stays last.');
        $form = $this->get('/admin/hardware/updates')->assertOk();

        $form->assertSee('<input type="hidden" name="etag['.A::id('front').']" value="'.e($this->piece('front', 'Front door')['etag']).'">', false);
        $form->assertSee('<input type="hidden" name="softwareVersion['.A::id('front').']" value="0.4.0">', false);
        $form->assertDontSee('etag['.A::id('stale').']', false);
        $form->assertSee('Install updates on all readers')->assertSee('Each one seen in the last 24 hours is updated.')->assertSee('action="http://localhost/admin/hardware/updates"', false);
        $form->assertSeeInOrder(['<option value="'.A::id('r5').'" selected>0.5.0</option>', '<option value="'.A::id('r4').'" >0.4.0</option>'], false);
        $form->assertDontSee('0.6.0');
    }

    public function test_update_all_orders_each_reader_seen_lately_and_leaves_out_one_on_a_higher_version_saying_how_many(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.installRelease', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);
        $this->api->respond('GET', '/api/v1/hardwareReleases', 200, A::list([$this->release('r5', '0.5.0', inUse: true)]));
        $this->api->respond('GET', '/api/v1/hardware', 200, A::list([
            $this->stating('front', 'Front door', '0.4.0'),
            ['software' => null] + $this->stating('back', 'Back door', null),
            $this->stating('high', 'Bench reader', '0.6.0'),
            $this->stating('same', 'Shop door', '0.5'),
            ['lastSeenAt' => $this->at('-25 hours')] + $this->stating('stale', 'Shed door', '0.4.0', 'offline'),
            $this->stating('new', 'New reader', null, 'notSetUp'),
            ['type' => 'wallDisplay'] + $this->stating('wall', 'Lobby screen', '0.4.0'),
        ]));
        foreach (['front', 'back'] as $word) {
            $this->api->respond('POST', '/api/v1/hardware/'.A::id($word).'/installRelease', 200, $this->stating($word, 'Ordered', '0.4.0'));
        }

        $drawn = ['front' => '0.4.0', 'back' => null, 'high' => '0.6.0', 'same' => '0.5', 'stale' => '0.4.0', 'wall' => '0.4.0'];
        $this->call('POST', '/admin/hardware/updates', $this->updateAllForm($drawn), [], [], InPlace::fromModal('http://localhost/admin/hardware'))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost/admin/hardware');

        $this->assertSame(['releaseId' => A::id('r5'), 'softwareVersion' => '0.4.0'], $this->api->callsTo('POST', '/api/v1/hardware/'.A::id('front').'/installRelease')[0]['body']);
        $this->assertSame(['releaseId' => A::id('r5'), 'softwareVersion' => null], $this->api->callsTo('POST', '/api/v1/hardware/'.A::id('back').'/installRelease')[0]['body']);
        $this->assertSame('"rf00000000000000000000000000000f1"', $this->api->callsTo('POST', '/api/v1/hardware/'.A::id('front').'/installRelease')[0]['headers']['If-Match'] ?? null, 'Each order carries the tag the form was drawn with for its piece.');
        foreach (['high', 'same', 'stale', 'new', 'wall'] as $word) {
            $this->assertSame([], $this->api->callsTo('POST', '/api/v1/hardware/'.A::id($word).'/installRelease'), $word.' is not ordered.');
        }
        $this->assertSame('Updates ordered', session(AdminFeedback::DONE));
    }

    public function test_update_all_says_how_many_were_refused_with_the_first_refusal_in_the_form_which_stays_open(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.installRelease', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);
        $this->api->respond('GET', '/api/v1/hardwareReleases', 200, A::list([$this->release('r5', '0.5.0', inUse: true)]));
        $this->api->respond('GET', '/api/v1/hardware', 200, A::list([$this->stating('front', 'Front door', '0.4.0'), $this->stating('back', 'Back door', '0.4.1'), $this->stating('side', 'Side door', '0.4.0')]));
        $this->api->respond('POST', '/api/v1/hardware/'.A::id('front').'/installRelease', 200, $this->stating('front', 'Front door', '0.4.0'));
        $this->api->respond('POST', '/api/v1/hardware/'.A::id('back').'/installRelease', 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->respond('POST', '/api/v1/hardware/'.A::id('side').'/installRelease', 422, A::refusal('unknownReference', 'That release is gone. Choose another.'));

        $this->call('POST', '/admin/hardware/updates', $this->updateAllForm(['front' => '0.4.0', 'back' => '0.4.0', 'side' => '0.4.0']), [], [], InPlace::fromModal('http://localhost/admin/hardware'))
            ->assertRedirect('http://localhost/admin/hardware/updates');

        $this->assertSame(['releaseId' => A::id('r5'), 'softwareVersion' => '0.4.0'], $this->api->callsTo('POST', '/api/v1/hardware/'.A::id('back').'/installRelease')[0]['body'], 'The order is held to the version the form showed.');
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/hardware/'.A::id('back').'/installRelease'), 'An order changed since is made again from the form opened again.');
        $this->api->respond('GET', '/api/v1/hardware', 200, A::list([$this->stating('front', 'Front door', '0.4.0')]));
        $form = $this->get('/admin/hardware/updates')->assertOk();
        $form->assertSeeInOrder(['data-mh-modal-refusal', 'Update ordered for 1 of 3 readers. 2 refused. Back door: Someone changed this since you opened it.'], false);
    }

    public function test_the_version_column_says_an_update_pending_or_not_taken_and_the_status_column_each_fault_escaped_on_one_line(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view']);
        $ordered = $this->at('-10 minutes');
        $long = str_repeat('The latch did not answer. ', 12);
        $this->api->respond('GET', '/api/v1/hardware', 200, A::list([
            ['release' => ['version' => '0.5.0', 'orderedAt' => $ordered], 'faults' => [['code' => 'latchStuck', 'part' => 'latch', 'text' => 'Latch <b>stuck</b>'], ['code' => 'latchSlow', 'part' => 'latch', 'text' => $long]], 'showing' => null, 'faultsReportedAt' => $this->at('-1 minute')] + $this->stating('front', 'Front door', '0.4.0'),
            ['releaseNotTaken' => ['version' => '0.5.0', 'orderedAt' => $this->at('-2 days'), 'fault' => "Signature\ndid not check"]] + $this->stating('back', 'Back door', '0.4.0'),
            $this->stating('mill', 'Mill', '0.4.0'),
        ]));

        $page = (string) $this->get('/admin/hardware')->assertOk()->getContent();
        $list = InPlace::part($page, ListHardware::LIST);

        $this->assertStringContainsString('<span class="badge bg-info-lt">Update pending</span> To 0.5.0, ordered '.app(OrganizationTime::class)->show(new \DateTimeImmutable($ordered)), $list);
        $this->assertStringContainsString('<span class="badge bg-warning-lt">Update to 0.5.0 not taken</span>', $list);
        $this->assertStringContainsString('>Signature did not check</div>', $list, 'A fault from a device is drawn on one line.');
        $this->assertStringContainsString('<span class="badge bg-danger-lt">Fault</span> <span title="Latch <b>stuck</b>">Latch &lt;b&gt;stuck&lt;/b&gt;</span>', $page, 'A fault is drawn as text, escaped: the page is written out as HTML writes an attribute, where a < is text.');
        $this->assertStringNotContainsString('<b>stuck</b></span>', $page);
        $this->assertStringContainsString('title="'.trim($long).'">'.mb_strimwidth(trim($long), 0, 120, '…').'</span>', $list, 'A long fault is cut, the whole of it its title.');
        $this->assertSame(2, substr_count($list, 'data-testid="hardwareFault"'));
        $this->assertSame(1, substr_count($list, 'Update pending'));
        $this->assertSame(1, substr_count($list, 'not taken'));
    }

    public function test_upload_delete_update_and_update_all_are_drawn_disabled_without_the_permission_to_manage_hardware(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view']);
        $this->api->respond('GET', '/api/v1/hardware', 200, A::list($this->pieces()));
        $this->api->respond('GET', '/api/v1/hardwareReleases', 200, A::list([$this->release('r5', '0.5.0', inUse: true)]));

        $page = $this->get('/admin/hardware')->assertOk();

        foreach (['deleteRelease', 'updateAll'] as $testid) {
            self::assertDisabledWith($page, $testid, ListHardware::MANAGE_NOT_GRANTED);
        }
        self::assertDisabledWith($this->piecePage($this->pieces()[0]), 'updateHardware', ListHardware::MANAGE_NOT_GRANTED);
        self::assertDisabledWith($page, 'addRelease', NoPermission::WORDS);
        $form = $this->get('/admin/hardware/releases/new')->assertOk();
        self::assertDisabledWith($form, 'modalSave', ListHardware::MANAGE_NOT_GRANTED);
        $form->assertSee('<fieldset disabled>', false);
    }

    public function test_the_list_and_the_head_read_in_place_draw_the_version_and_status_columns_and_update_all(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.installRelease', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);
        $this->api->respond('GET', '/api/v1/hardwareReleases', 200, A::list([$this->release('r5', '0.5.0', inUse: true)]));
        $this->api->respond('GET', '/api/v1/hardware', 200, A::list([['release' => ['version' => '0.5.0', 'orderedAt' => $this->at('-1 minute')], 'faults' => [['code' => 'updateFailed', 'part' => 'update', 'text' => 'Download cut off']], 'showing' => null, 'faultsReportedAt' => $this->at('-5 seconds')] + $this->stating('front', 'Front door', '0.4.0')]));

        $read = (string) $this->get('/admin/hardware', InPlace::read(ListHardware::LIST.' '.ListHardware::HEAD))->assertOk()->getContent();

        $parts = InPlace::parts($read, ListHardware::LIST.' '.ListHardware::HEAD);
        $this->assertStringContainsString('Update pending', $parts[ListHardware::LIST]);
        $this->assertStringContainsString('Download cut off', $parts[ListHardware::LIST]);
        $this->assertStringContainsString('href="http://localhost/admin/hardware/updates"', $parts[ListHardware::HEAD], 'Update all is drawn as the pieces now stand.');
    }

    /**
     * Delete a piece in place from its page, through the dialog that confirms it is you: the press is
     * refused for a reauthentication, the page draws the dialog, and its answer sends the press again.
     *
     * @param  array<string, mixed>  $piece  The piece as readHardware answers it.
     * @param  int  $status  The status the second send answers with.
     * @param  ?array<string, mixed>  $response  What it answers.
     * @return string The piece's page after it.
     */
    private function retireThroughTheDialog(array $piece, int $status, ?array $response): string
    {
        $id = (string) $piece['id'];
        $page = '/admin/hardware/'.$id;
        $api = '/api/v1/hardware/'.$id;
        $this->api->respond('DELETE', $api, 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->respond('DELETE', $api, $status, $response);

        $this->call('DELETE', $page, ['etag' => self::TAG], [], [], InPlace::pressed(ShowHardware::DETAILS, 'http://localhost'.$page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $this->api->respond('GET', $api, 200, $piece);
        $this->from('http://localhost'.$page)->get($page, InPlace::read(ShowHardware::DETAILS))->assertOk()->assertSee('data-mh-confirm', false);
        $dialog = session(Reauthentications::DIALOG_KEY);
        $this->assertIsArray($dialog, 'The page the script goes to draws the dialog, kept for that load.');
        $state = $dialog['state'];
        $this->assertIsString($state);

        $this->from('http://localhost'.$page)->call('DELETE', $page, [Reauthentications::STATE_FIELD => $state, Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456'])
            ->assertRedirect($page);

        $sent = $this->api->callsTo('DELETE', $api);
        $this->assertCount(2, $sent, 'The press is sent once before the dialog and once after it, and never again.');
        $this->assertEquals($sent[0]['body'], $sent[1]['body'], 'After the dialog the press is sent as it was made.');
        $this->assertNull(session(Reauthentications::SESSION_KEY.'.'.$state), 'A waiting press is sent once.');

        return (string) $this->piecePage($status === 200 && $response !== null ? $response : $piece)->getContent();
    }

    /**
     * Make a press of a piece's page in place, and read the page again as the script does.
     *
     * @param  string  $method  The press's method.
     * @param  string  $path  Where it is sent.
     * @param  array<string, mixed>  $piece  The piece as the page reads it after the press.
     * @param  string  $done  The sentence the page says.
     * @return string The page read again.
     */
    private function pressInPlace(string $method, string $path, array $piece, string $done): string
    {
        $page = 'http://localhost/admin/hardware/'.$piece['id'];
        $this->call($method, $path, ['etag' => self::TAG], [], [], InPlace::pressed(ShowHardware::DETAILS, $page))->assertNoContent();
        $this->api->respond('GET', '/api/v1/hardware/'.$piece['id'], 200, $piece);
        $read = $this->get($page, InPlace::read(ShowHardware::DETAILS))->assertOk();
        $read->assertDontSee('data-testid="done"', false);

        return (string) $read->getContent();
    }

    /**
     * A piece's page, the piece as readHardware answers it.
     *
     * @param  array<string, mixed>  $piece  The piece.
     * @return TestResponse<Response>
     */
    private function piecePage(array $piece): TestResponse
    {
        $this->api->respond('GET', '/api/v1/hardware/'.$piece['id'], 200, $piece);

        // Read as from the page itself, so a page opened earlier in the test is not taken for where it was opened from.
        return $this->from('http://localhost/admin/hardware/'.$piece['id'])->get('/admin/hardware/'.$piece['id'])->assertOk();
    }

    public function test_while_plain_http_is_on_a_banner_stands_above_the_list_the_head_leads_to_the_setting_and_each_legacy_piece_is_marked(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'system.setting.view', 'system.setting.edit']);
        $this->api->respond('GET', '/api/v1/hardware', 200, A::list([$this->legacy(), $this->piece('front', 'Front door')]));
        $this->api->respond('GET', '/api/v1/settings/'.HardwareWords::PLAIN_HTTP_SETTING, 200, self::plainHttp(true));

        $page = $this->get('/admin/hardware')->assertOk();

        $html = (string) $page->getContent();
        $banner = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('[data-testid="plainHttpBanner"]');
        $this->assertNotNull($banner, 'The banner is drawn.');
        $this->assertStringContainsString('alert-danger', (string) $banner->getAttribute('class'));
        $this->assertSeeInOrderIn($html, ['Plain HTTP setting', 'Plain HTTP is on for legacy hardware', 'This is not secure', 'it turns itself off when none is left', 'id="hardwareList"']);
        $this->assertStringNotContainsString('plainHttpBanner', substr($html, (int) strpos($html, 'id="hardwareList"')), 'It stands outside the part a press redraws.');
        $this->assertNull($banner->querySelector('a, button'), 'The banner holds words alone.');
        $link = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('[data-testid="plainHttpSetting"]');
        $this->assertSame(['A', 'http://localhost/admin/settings/'.HardwareWords::PLAIN_HTTP_SETTING], [$link?->tagName, $link?->getAttribute('href')], 'The head leads to the setting.');
        $marks = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelectorAll('[data-testid="hardwarePlainHttp"]');
        $this->assertCount(1, $marks, 'The legacy piece alone is marked.');
        $this->assertStringNotContainsString(HardwareWords::PLAIN_HTTP_OFF, $html);
    }

    public function test_while_plain_http_is_off_no_banner_is_drawn_and_a_legacy_piece_says_its_calls_are_refused(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'system.setting.view', 'system.setting.edit']);
        $this->api->respond('GET', '/api/v1/hardware', 200, A::list([$this->legacy()]));
        $this->api->respond('GET', '/api/v1/settings/'.HardwareWords::PLAIN_HTTP_SETTING, 200, self::plainHttp(false));

        $page = $this->get('/admin/hardware')->assertOk();

        $page->assertDontSee('Plain HTTP is on for legacy hardware');
        $page->assertSeeInOrder(['Side door', 'Legacy reader', 'Access card', 'Plain HTTP', HardwareWords::PLAIN_HTTP_OFF]);
    }

    public function test_a_person_who_may_not_read_settings_is_shown_the_red_status_and_no_banner_and_the_setting_is_not_read(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view']);
        $this->api->respond('GET', '/api/v1/hardware', 200, A::list([$this->legacy()]));

        $page = $this->get('/admin/hardware')->assertOk();

        $page->assertDontSee('Plain HTTP is on for legacy hardware')->assertDontSee(HardwareWords::PLAIN_HTTP_OFF);
        $page->assertSee('Plain HTTP');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/settings/'.HardwareWords::PLAIN_HTTP_SETTING));
        $this->piecePage($this->legacy())->assertSee('Plain HTTP')->assertDontSee(HardwareWords::PLAIN_HTTP_OFF);
        $this->assertCount(0, $this->api->callsTo('GET', '/api/v1/settings/'.HardwareWords::PLAIN_HTTP_SETTING), 'Nor on the piece\'s page.');
    }

    public function test_the_heads_way_to_the_setting_is_drawn_disabled_for_a_person_who_may_not_change_settings(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'system.setting.view']);
        $this->api->respond('GET', '/api/v1/hardware', 200, A::list([$this->legacy()]));
        $this->api->respond('GET', '/api/v1/settings/'.HardwareWords::PLAIN_HTTP_SETTING, 200, self::plainHttp(true));

        self::assertDisabledWith($this->get('/admin/hardware')->assertOk(), 'plainHttpSetting', NoPermission::WORDS);
    }

    public function test_a_legacy_pieces_page_is_marked_draws_no_screen_and_reads_access_cards_alone(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.edit', 'system.setting.view']);
        $this->api->respond('GET', '/api/v1/settings/'.HardwareWords::PLAIN_HTTP_SETTING, 200, self::plainHttp(false));
        $this->choices();

        $page = $this->piecePage($this->legacy());

        $page->assertSeeInOrder(['Plain HTTP', HardwareWords::PLAIN_HTTP_OFF]);
        $html = (string) $page->getContent();
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $this->assertNull($document->querySelector('[data-testid="hardwareScreenGroup"]'), 'No Screen is drawn.');
        foreach (['badge', 'sessionPass'] as $credential) {
            $tick = $document->querySelector('[data-testid="credentialType-'.$credential.'"]');
            $this->assertNotNull($tick);
            $this->assertTrue($tick->hasAttribute('disabled'), $credential.' is drawn disabled.');
            $this->assertStringContainsString('A legacy reader reads access cards only.', (string) $tick->textContent);
        }
        $this->assertFalse((bool) $document->querySelector('[data-testid="credentialType-accessCard"]')?->hasAttribute('disabled'));
    }

    public function test_add_hardware_offers_the_legacy_reader_with_areas_alone_and_the_ticks_it_may_read(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.edit']);
        $this->choices();

        $page = $this->get('/admin/hardware/new')->assertOk();

        $page->assertSee('Legacy reader');
        $document = HTMLDocument::createFromString((string) $page->getContent(), LIBXML_NOERROR);
        $this->assertSame('type:reader wallDisplay', $document->querySelector('option[value="tool:'.A::id('spare').'"]')?->getAttribute('data-mh-enabled-when'), 'A tool is not offered to a legacy reader.');
        $this->assertFalse((bool) $document->querySelector('option[value="area:'.A::id('main').'"]')?->hasAttribute('data-mh-enabled-when'), 'An area is offered to every type.');
        $badge = $document->querySelector('[data-testid="credentialType-badge"]');
        $this->assertNotNull($badge);
        $this->assertSame('type:reader wallDisplay checkInTablet cameraBarcodeReader', $badge->getAttribute('data-mh-enabled-when'));
        $this->assertStringContainsString('A legacy reader reads access cards only.', (string) $badge->textContent);
        $this->assertSame('type:reader wallDisplay checkInTablet legacyReader', $document->querySelector('[data-testid="credentialType-accessCard"]')?->getAttribute('data-mh-enabled-when'), 'A camera barcode reader reads no card.');

        $this->api->respond('POST', '/api/v1/hardware', 201, $this->legacy());
        $this->from('/admin/hardware/new')->post('/admin/hardware', ['name' => 'Side door', 'type' => 'legacyReader', 'idempotencyKey' => str_repeat('a', 32)])->assertRedirect('/admin/hardware/'.A::id('side'));
        $this->assertSame(['name' => 'Side door', 'type' => 'legacyReader'], $this->api->callsTo('POST', '/api/v1/hardware')[0]['body'], 'The ticks it may not read, drawn disabled, are not sent, and the server starts its own.');
    }

    /**
     * The pieces the list answers: two online, one of them never seen, the other with its key shown; one
     * offline; one not set up; one revoked; one retired.
     *
     * @return list<array<string, mixed>>
     */
    private function pieces(): array
    {
        return [
            ['lastSeenAt' => $this->at('-8 seconds'), 'software' => ['name' => 'makerhome-reader', 'version' => '1.4.0'], 'screen' => ['layout' => 'welcome', 'values' => new \stdClass, 'url' => null],
                'key' => ['id' => A::id('frontKey'), 'etag' => '"r6a1f0c3e9b2d4a5f60718293a4b5c6d7"', 'publicId' => 'pubfront', 'name' => 'Front door reader', 'allowedNetworks' => ['buildingNetwork' => true, 'ranges' => []]]] + $this->piece('front', 'Front door'),
            ['lastSeenAt' => $this->at('-6 minutes')] + $this->piece('laser', 'Laser 1', 'offline'),
            $this->piece('mill', 'Mill'),
            $this->piece('new', 'New reader', 'notSetUp'),
            ['lastSeenAt' => $this->at('-2 hours')] + $this->piece('old', 'Old door', 'revoked'),
            $this->piece('gone', 'Gone reader', 'retired'),
        ];
    }

    /**
     * A reader as the API answers it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @param  string  $state  Where it stands.
     * @return array<string, mixed>
     */
    private function piece(string $word, string $name, string $state = 'online'): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"r20fcd0d208b55b94bdcadd531e3c3dc7"', 'name' => $name, 'createdAt' => $this->at('-1 day'), 'type' => 'reader', 'credentialTypes' => ['badge', 'sessionPass'], 'location' => null, 'area' => null, 'inService' => true, 'outOfServiceReason' => null, 'state' => $state,
            'lastSeenAt' => null, 'software' => null, 'release' => null, 'releaseNotTaken' => null, 'faults' => [], 'showing' => null, 'faultsReportedAt' => null,
            'screen' => ['layout' => '', 'values' => new \stdClass, 'url' => null], 'pointedAt' => null, 'session' => null, 'unlockedUntil' => null, 'unlock' => null, 'unlockedFor' => null, 'cannotUnlockReason' => null, 'settings' => new \stdClass, 'webhookSubscription' => null, 'key' => null, 'addedBy' => null,
        ];
    }

    /**
     * A legacy reader as the API answers it (SEC-68).
     *
     * @return array<string, mixed>
     */
    private function legacy(): array
    {
        return ['type' => 'legacyReader', 'credentialTypes' => ['accessCard']] + $this->piece('side', 'Side door');
    }

    /**
     * The setting of plain HTTP for legacy hardware as the API answers it.
     *
     * @param  bool  $on  Whether it is on.
     * @return array<string, mixed>
     */
    private static function plainHttp(bool $on): array
    {
        return ['key' => HardwareWords::PLAIN_HTTP_SETTING, 'etag' => '"r5b4a39281706f5e4d3c2b1a098f7e6d6"', 'secret' => false, 'isSet' => $on, 'type' => 'boolean', 'group' => 'sysSettings', 'pluginCapability' => null, 'transportSetting' => null, 'itemType' => null, 'keyed' => false, 'value' => $on, 'updatedAt' => null, 'default' => false];
    }

    /**
     * A wall display as the API answers it.
     *
     * @param  string  $layout  The layout it shows, or empty for none.
     * @return array<string, mixed>
     */
    private function wallDisplay(string $layout): array
    {
        return ['type' => 'wallDisplay', 'credentialTypes' => [], 'screen' => ['layout' => $layout, 'values' => new \stdClass, 'url' => null]] + $this->piece('wall', 'Wall by the door');
    }

    /**
     * A key just made or replaced for a piece, as the API answers it: shown once, with its QR code and the
     * server's address.
     *
     * @param  string  $word  The word the piece's id is made from.
     * @param  string  $name  The piece's name, which the key is named after.
     * @return array<string, mixed>
     */
    private function made(string $word, string $name): array
    {
        return [
            'integrationKey' => ['hardware' => $this->keyHardware($word, $name), 'heartbeatIntervalSeconds' => 30, 'allowedNetworks' => ['buildingNetwork' => true, 'ranges' => []]] + A::integrationKey('newKey', $name, ['access.access.check', 'access.toolSession.end']),
            'key' => self::KEY, 'etag' => '"r7f3e2d1c0b9a8f7e6d5c4b3a29180706"', 'serverUrl' => self::SERVER, 'serverCertificateFingerprint' => null, 'send' => null, 'qrCode' => self::IMAGE,
        ];
    }

    /**
     * The piece a key is tied to, as a key's answer names it.
     *
     * @param  string  $word  The word the piece's id is made from.
     * @param  string  $name  Its name.
     * @return array<string, mixed>
     */
    private function keyHardware(string $word, string $name): array
    {
        return ['id' => A::id($word), 'etag' => '"r20fcd0d208b55b94bdcadd531e3c3dc7"', 'name' => $name, 'type' => 'reader'];
    }

    /**
     * The setting of the building network's ranges, as the API answers it.
     *
     * @param  list<string>  $ranges  Its ranges.
     * @return array<string, mixed>
     */
    private static function buildingNetwork(array $ranges): array
    {
        return ['key' => ShowHardware::BUILDING_NETWORK, 'etag' => '"r5b4a39281706f5e4d3c2b1a098f7e6d5"', 'secret' => false, 'isSet' => $ranges !== [], 'type' => 'structured', 'group' => 'sysSettings', 'pluginCapability' => null, 'transportSetting' => null, 'itemType' => null, 'keyed' => false, 'value' => $ranges, 'updatedAt' => null, 'default' => []];
    }

    /**
     * A release as the API answers one: a reader's program uploaded two days ago by an admin.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $version  Its version.
     * @param  bool  $inUse  Whether a piece states it runs it.
     * @return array<string, mixed>
     */
    private function release(string $word, string $version, bool $inUse = false): array
    {
        return [
            'id' => A::id($word), 'etag' => '"r3c2b1a0f9e8d7c6b5a49382716051f2e"', 'type' => 'reader', 'version' => $version, 'sizeBytes' => 4_404_019,
            'sha256' => str_repeat('ab', 32), 'createdAt' => $this->at('-2 days'), 'uploadedBy' => A::personSummary('uploader', 'Sample Admin'), 'inUse' => $inUse,
        ];
    }

    /**
     * A piece with a working key, seen a moment ago, that states the version of the reader's software it runs.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @param  ?string  $version  The version it states; null for none.
     * @param  string  $state  Its state.
     * @return array<string, mixed>
     */
    private function stating(string $word, string $name, ?string $version, string $state = 'online'): array
    {
        return ['lastSeenAt' => $this->at('-8 seconds'), 'software' => ['name' => 'makerhome-reader', 'version' => $version]] + $this->piece($word, $name, $state);
    }

    /**
     * What Update all's form sends: the release 0.5.0 chosen, and for each piece it was drawn with, its tag
     * and the version it showed it stating.
     *
     * @param  array<string, ?string>  $drawn  The version shown for each piece, by the word its id is made from; null for none.
     * @return array<string, mixed>
     */
    private function updateAllForm(array $drawn): array
    {
        $form = ['releaseId' => A::id('r5'), 'etag' => [], 'softwareVersion' => []];
        foreach ($drawn as $word => $version) {
            $form['etag'][A::id($word)] = '"rf00000000000000000000000000000f1"';
            if ($version !== null) {
                $form['softwareVersion'][A::id($word)] = $version;
            }
        }

        return $form;
    }

    /**
     * Assert that a part of a page holds these strings in this order.
     *
     * @param  string  $html  The part.
     * @param  list<string>  $strings  The strings.
     */
    private function assertSeeInOrderIn(string $html, array $strings): void
    {
        $at = 0;
        foreach ($strings as $string) {
            $found = strpos($html, $string, $at);
            $this->assertNotFalse($found, $string.' is drawn after what came before it.');
            $at = $found + strlen($string);
        }
    }

    /**
     * Assert that a control is drawn disabled, with its words as its title.
     *
     * @param  TestResponse<Response>  $page  The page.
     * @param  string  $testid  The control.
     * @param  string  $words  What it says.
     */
    private static function assertDisabledWith(TestResponse $page, string $testid, string $words): void
    {
        $control = HTMLDocument::createFromString((string) $page->getContent(), LIBXML_NOERROR)->querySelector('[data-testid="'.$testid.'"]');
        self::assertNotNull($control, $testid.' is drawn.');
        self::assertSame('BUTTON', $control->tagName);
        self::assertTrue($control->hasAttribute('disabled'), $testid.' is disabled.');
        self::assertSame($words, $control->getAttribute('title'));
    }

    /**
     * A moment as the API writes it, relative to the test's own.
     *
     * @param  string  $change  How far from it, as `+1 hour`.
     */
    private function at(string $change): string
    {
        return $this->now->modify($change)->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * The API's answers for the lists a form of hardware chooses from: one tool, and a building with a
     * shop inside it and a retired shop.
     */
    private function choices(): void
    {
        $this->api->respond('GET', '/api/v1/hardware', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/tools', 200, A::list([PlaceScreensTest::tool('spare', 'Spare saw'), PlaceScreensTest::tool('laser', 'Laser engraver', ['id' => A::id('wood'), 'etag' => '"r11f6443dd60a5f9d39b4101c1013c907"', 'name' => 'Wood shop'])]));
        $this->api->respond('GET', '/api/v1/areas', 200, A::list([
            PlaceScreensTest::area('wood', 'Wood shop', parent: 'main'),
            PlaceScreensTest::area('main', 'Main building'),
            ['retiredAt' => PlaceScreensTest::moment()] + PlaceScreensTest::area('old', 'Old shop'),
        ]));
    }
}
