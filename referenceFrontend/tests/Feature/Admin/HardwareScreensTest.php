<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Hardware\ChangeHardware;
use App\Http\Controllers\Admin\Hardware\ListHardware;
use App\Http\Middleware\AnswerModal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\OrganizationTime;
use App\Services\Admin\Reauthentications;
use App\Support\Kit\NoPermission;
use Carbon\CarbonImmutable;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The Hardware page (docs/design.md D38, R586, R519, R576, INT-14, ACC-24, HW-4), with the client faked: each
 * piece with its type, the types of credential it reads, its location, its status in plain words and when it was last seen, its key
 * with the networks it may be used from, its version, its screen and its demonstration; Set up offered
 * only for a piece that holds no working key, sending its type's preset and its id to makeIntegrationKey
 * and showing the key once with its QR code and the server's address, and drawn disabled without the
 * permission to make keys and while the building network is empty; Replace key showing the new key once;
 * Revoke key's box reading the key for its tag; adding a piece, through the dialog that confirms it is
 * you, redrawing the list with the new row, Add hardware sending the types ticked only where they were
 * changed; retiring; starting a demonstration and ending one; the page marked to be read again; the entry of the Access group; and the
 * Readers page gone. A system admin and an area's steward each see what the server answers them. A
 * viewer is drawn every change disabled, and the page drawn with its view permission alone leaves out no
 * control. Each press but Set up and Replace key, and each modal of the page, acts in place: its answer
 * redraws the list, with its sentence as the notice, and a refused press on a row is said as the notice,
 * with the piece's name, since the list reads itself again. Each row carries the moment its piece was
 * last seen, which the list's script compares at each read to make the dot beside its status beat.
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
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.endDemonstration', 'access.hardware.installRelease', 'access.hardware.startDemonstration', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete', 'system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list($this->pieces()));

        $page = $this->get('/admin/hardware');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Hardware');
        $this->assertSame(['limit' => '200'], $this->api->callsTo('GET', '/api/v1/hardware')[0]['query']);
        $page->assertSee('Everything attached or placed here: readers, tablets, stations and screens.');
        $page->assertSeeInOrder(['Name', 'Type', 'Reads', 'Location', 'Status', 'Key', 'Version', 'Screen', 'Demonstration']);
        $page->assertDontSee('Says it is')->assertDontSee('Nothing yet')->assertDontSee('Its own words')->assertDontSee('Heartbeat')->assertDontSee('Where')
            ->assertDontSee('Overdue')->assertDontSee('Cut off')->assertDontSee('heard')->assertDontSee('Change what it shows')->assertDontSee('set-up code');
        $page->assertSeeInOrder(['Front door', 'Reader', 'Badge, Class pass', 'None', 'Online', 'Last seen 8 seconds ago', 'Front door reader', 'Building network', 'makerhome-reader 1.4.0', 'welcome', 'None', 'Replace key', 'Revoke key', 'Edit']);
        $page->assertSee('href="http://localhost/admin/keys/'.A::id('frontKey').'" data-testid="hardwareKeyName"', false);
        $page->assertSeeInOrder(['Laser 1', 'Offline', 'Last seen 6 minutes ago', 'Set up', 'Unknown', 'In a demonstration', 'Laser cutter, until', 'It lets nobody in until the demonstration ends.']);
        $page->assertSeeInOrder(['Mill', 'Online', 'Never seen', 'Unknown']);
        $page->assertSeeInOrder(['New reader', 'Not set up', 'None', 'Set up']);
        $page->assertSeeInOrder(['Old door', 'Revoked', 'Last seen 2 hours ago', 'Unknown', 'Default', 'Set up']);
        $page->assertSeeInOrder(['Gone reader', 'Deleted']);
        $page->assertSee('<div id="hardwareList" data-mh-part data-mh-read-again="5" data-mh-target="hardwareHead">', false)->assertDontSee('readAgain.js', false);
        $page->assertSee('href="http://localhost/admin/hardware/new" data-mh-modal data-mh-target="hardwareList"', false);
        $page->assertDontSee('not built yet');
        $html = (string) $page->getContent();
        $this->assertSame(5, substr_count($html, 'data-testid="editHardware"'), 'Edit is offered for every piece that is not retired.');
        $this->assertSame(2, substr_count($html, 'data-testid="setUpHardware"'), 'Set up is offered for the piece not set up and the piece revoked alone.');
        $this->assertSame(3, substr_count($html, 'data-testid="replaceHardwareKey"'), 'Replace key is offered for pieces online or offline alone.');
        $this->assertSame(3, substr_count($html, 'data-testid="revokeHardwareKey"'), 'Revoke key is offered for pieces online or offline alone.');
        $this->assertSame(5, substr_count($html, 'data-testid="retireHardware"'), 'A retired piece is offered nothing.');
        $this->assertSame(1, substr_count($html, 'class="badge me-1 mh-heartbeat-mark bg-warning"'), 'The offline piece alone has the dot of offline.');
        $page->assertDontSee('/admin/readers', false);
    }

    public function test_an_area_steward_sees_what_the_server_answers_them_and_a_viewer_is_drawn_every_change_disabled(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view']);
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list([$this->piece('front', 'Front door')]));

        $page = $this->get('/admin/hardware');

        self::assertAdminPage($page);
        $page->assertSee('Front door')->assertDontSee('Laser 1');
        foreach (['addHardware', 'editHardware', 'retireHardware', 'startDemonstration'] as $testid) {
            PlaceScreensTest::assertDrawnDisabled($page, $testid);
        }
        self::assertDisabledWith($page, 'replaceHardwareKey', ListHardware::MANAGE_KEYS_NOT_HELD);
        self::assertDisabledWith($page, 'revokeHardwareKey', ListHardware::MANAGE_KEYS_NOT_HELD);
        $page->assertDontSee('href="http://localhost/admin/hardware/new"', false)->assertDontSee('data-testid="setUpHardware"', false);
    }

    public function test_a_piece_whose_door_is_kept_unlocked_says_until_when_and_a_locked_one_says_nothing(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view']);
        $until = $this->now->setTime(21, 15);
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list([
            ['unlockedUntil' => $until->format('Y-m-d\TH:i:s\Z')] + $this->piece('front', 'Front door'),
            $this->piece('mill', 'Mill'),
        ]));

        $html = (string) $this->get('/admin/hardware')->assertOk()->getContent();

        $this->assertStringContainsString('<span class="badge bg-warning-lt" data-testid="hardwareUnlocked">Unlocked until 9:15 PM</span>', $html);
        $this->assertSame(1, substr_count($html, 'data-testid="hardwareUnlocked"'), 'A piece whose unlockedUntil is null says nothing of it.');
    }

    public function test_the_hardware_page_drawn_with_the_view_permission_alone_leaves_out_no_control(): void
    {
        $this->assertControlsDisabledNotLeftOut('/admin/hardware', [PermissionKey::AccessHardwareView, PermissionKey::AccessHardwareReleaseView], function (): void {
            $this->api->answer('GET', '/api/v1/hardware', 200, A::list($this->pieces()));
            $this->api->fallback('GET', '/api/v1/settings/'.ListHardware::BUILDING_NETWORK, 200, self::buildingNetwork(['192.0.2.0/24']));
        });
    }

    public function test_an_admin_who_may_not_see_hardware_is_not_offered_the_page_and_is_shown_the_refusal(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->answer('GET', '/api/v1/hardware', 403, A::refusal('permissionMissing', 'You may not see the hardware.', permission: 'access.hardware.view'));

        $page = $this->get('/admin/hardware');

        self::assertAdminPage($page, 403);
        self::assertMenuDisables($page, 'Hardware');
        $page->assertSee('You may not see the hardware.');
    }

    public function test_the_readers_page_is_gone(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'system.integrationKey.view']);

        $this->get('/admin/readers')->assertNotFound();
        $this->get('/admin/readers/'.A::id('front').'/demonstration')->assertNotFound();
        // A form sent to an address that names nothing is answered as one to any such address.
        $nothing = $this->put('/admin/nothingHere/'.A::id('front'))->getStatusCode();
        $this->put('/admin/readers/'.A::id('front').'/demonstration', ['choice' => 'frontDoor'])->assertStatus($nothing);
        $this->delete('/admin/readers/'.A::id('front').'/demonstration')->assertStatus($nothing);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/hardware/'.A::id('front').'/startDemonstration'));
    }

    public function test_adding_a_reader_asks_for_the_reauthentication_and_redraws_the_list_with_its_set_up(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.endDemonstration', 'access.hardware.installRelease', 'access.hardware.startDemonstration', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $this->choices();
        $form = $this->get('/admin/hardware/new');
        self::assertAdminPage($form);
        $form->assertSeeInOrder(['<label class="form-label" for="hardwareLocation">Location</label>', 'None', 'Main building', 'Wood shop', 'Laser cutter', 'Spare saw', 'The area it is in, or the tool it is on.'], false);
        $form->assertSee('Laser cutter (tool)</option>', false)->assertSee('Wood shop</option>', false)->assertDontSee('Wood shop (tool)', false);
        $form->assertDontSee('Where it is');
        $form->assertSee("\u{00A0}\u{00A0}\u{00A0}Wood shop", false)->assertSee("\u{00A0}\u{00A0}\u{00A0}\u{00A0}\u{00A0}\u{00A0}Laser cutter", false)->assertDontSee('Old shop');
        $form->assertSee('value="tool:'.A::id('laser').'"', false)->assertSee('value="area:'.A::id('wood').'"', false);
        $form->assertDontSee('name="areaId"', false)->assertDontSee('<optgroup', false);
        $form->assertSee('value="reader" required checked', false)->assertSee('name="idempotencyKey"', false);
        $form->assertSee('action="http://localhost/admin/hardware" data-testid="hardwareForm"', false)->assertDontSee('data-mh-shown-once', false)->assertDontSee('set-up code');
        $form->assertSee('<legend class="form-label required">Type</legend>', false);
        $form->assertSeeInOrder(['<legend class="form-label">Reads</legend>', 'value="badge" checked', 'Badge', 'value="classPass" checked', 'Class pass', 'value="accessCard"', 'Access card'], false);
        $form->assertDontSee('value="accessCard" checked', false);
        preg_match('/name="idempotencyKey" value="([0-9a-f]{32})"/', (string) $form->getContent(), $key);

        $answer = $this->sendThroughReauthentication('POST', '/api/v1/hardware', 201, $this->piece('new', 'Laser 2', 'notSetUp'), '/admin/hardware/new', 'POST', '/admin/hardware', ['name' => 'Laser 2', 'type' => 'reader', 'credentialTypes' => ['badge', 'accessCard'], 'idempotencyKey' => $key[1] ?? ''], 'addHardware', []);

        $answer->assertRedirect('/admin/hardware')->assertSessionHas(AdminFeedback::DONE, 'Laser 2 was added. Set it up to give it its key.');
        $sent = $this->api->callsTo('POST', '/api/v1/hardware')[1];
        $this->assertSame(['name' => 'Laser 2', 'type' => 'reader', 'credentialTypes' => ['badge', 'accessCard']], $sent['body'], 'The types ticked are sent, in the order of the list.');
        $this->assertSame($key[1] ?? null, $sent['headers']['Idempotency-Key'] ?? null);
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list([$this->piece('new', 'Laser 2', 'notSetUp')]));
        $list = InPlace::part((string) $this->get('/admin/hardware', InPlace::read(ListHardware::LIST))->assertOk()->getContent(), ListHardware::LIST);
        $this->assertStringContainsString('Laser 2', $list);
        $this->assertMatchesRegularExpression('#action="http://localhost/admin/hardware/'.A::id('new').'/key" data-mh-page#', $list, 'The new row offers Set up.');
    }

    public function test_add_hardware_saved_in_its_modal_closes_into_the_list_redrawn(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.endDemonstration', 'access.hardware.installRelease', 'access.hardware.startDemonstration', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);
        $this->api->answer('POST', '/api/v1/hardware', 201, $this->piece('new', 'Laser 2', 'notSetUp'));

        $this->call('POST', '/admin/hardware', ['name' => 'Laser 2', 'type' => 'reader', 'credentialTypes' => ['badge', 'classPass'], 'idempotencyKey' => str_repeat('b', 32)], [], [], InPlace::fromModal('http://localhost/admin/hardware'))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost/admin/hardware');
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list([$this->piece('new', 'Laser 2', 'notSetUp')]));
        $page = $this->get('/admin/hardware', InPlace::read(ListHardware::LIST))->assertOk();

        $page->assertSee('data-mh-notice data-testid="done">Laser 2 was added. Set it up to give it its key.</div>', false);
        $this->assertStringContainsString('data-testid="setUpHardware"', InPlace::part((string) $page->getContent(), ListHardware::LIST));
    }

    public function test_add_hardware_left_with_its_starting_ticks_sends_no_types_so_the_server_starts_its_own(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.endDemonstration', 'access.hardware.installRelease', 'access.hardware.startDemonstration', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);
        $this->api->answer('POST', '/api/v1/hardware', 201, $this->piece('new', 'Laser 3', 'notSetUp'));

        $this->from('/admin/hardware/new')->post('/admin/hardware', ['name' => 'Laser 3', 'type' => 'reader', 'credentialTypes' => ['classPass', 'badge'], 'idempotencyKey' => str_repeat('a', 32)])->assertRedirect('/admin/hardware');

        $this->assertSame(['name' => 'Laser 3', 'type' => 'reader'], $this->api->callsTo('POST', '/api/v1/hardware')[0]['body'], 'Ticks left as drawn are not sent, in any order.');
    }

    public function test_an_unknown_type_is_refused_before_the_api_is_asked(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.endDemonstration', 'access.hardware.installRelease', 'access.hardware.startDemonstration', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);

        $this->choices();
        $this->assertBackWithRefusal($this->from('/admin/hardware/new')->post('/admin/hardware', ['name' => 'Lamp', 'type' => 'lamp']), '/admin/hardware/new', 'Choose what type of hardware it is.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/hardware'));
    }

    public function test_set_up_sends_the_types_preset_and_the_pieces_id_and_shows_the_key_once_with_its_qr_code_and_the_servers_address(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.endDemonstration', 'access.hardware.installRelease', 'access.hardware.startDemonstration', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $id = A::id('old');
        $this->api->answer('GET', '/api/v1/hardware/'.$id, 200, $this->piece('old', 'Old door', 'revoked'));

        $answer = $this->sendThroughReauthentication('POST', '/api/v1/integrationKeys', 201, $this->made('old', 'Old door'), '/admin/hardware', 'POST', '/admin/hardware/'.$id.'/key', [], 'makeIntegrationKey', []);

        $answer->assertStatus(201)->assertSee('<title>Set up Old door', false)->assertSee('>Set up Old door</h1>', false);
        $answer->assertSee('value="'.self::KEY.'" readonly', false)->assertSee('value="'.self::SERVER.'" readonly', false)->assertSee('Server address');
        $answer->assertSee('src="data:image/svg+xml;base64,'.base64_encode(self::IMAGE).'"', false)->assertSee('class="mh-set-up-qr"', false)->assertSee('data-testid="wifiName"', false)->assertSee('/assets/wifiCode.js', false);
        $answer->assertSee("Hold this up to the device's scanner, or type the key and the address on the device.", false)->assertSee('It is shown this once and never again.');
        $this->assertSame(1, preg_match('#data-mh-wifi data-testid="wifi">(.*?)Back to the hardware#s', (string) $answer->getContent(), $wifi));
        $this->assertStringNotContainsString('name=', $wifi[1] ?? '', 'The Wi-Fi fields belong to no form, so nothing typed is sent.');
        $this->assertStringNotContainsString('<form', $wifi[1] ?? '');
        $answer->assertSee('href="http://localhost/admin/hardware">Back to the hardware', false);
        $this->assertStringContainsString('no-store', (string) $answer->headers->get('Cache-Control'));
        $this->assertSame([
            'name' => 'Old door', 'permissions' => ['access.access.check', 'access.toolSession.end'], 'heartbeatIntervalSeconds' => 30, 'hardwareId' => $id, 'allowedNetworks' => ['buildingNetwork' => true, 'ranges' => []],
        ], $this->api->callsTo('POST', '/api/v1/integrationKeys')[1]['body'], 'The preset of its type, its name and its id are sent.');
        $this->assertArrayNotHasKey('Idempotency-Key', $this->api->callsTo('POST', '/api/v1/integrationKeys')[1]['headers'], 'A kept answer would keep the key.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/specification'), 'The preset is the client\'s, and the contract is not read.');
        $kept = (string) json_encode($this->app->make('session.store')->all());
        $this->assertStringContainsString('_token', $kept, 'The session read is the request\'s own.');
        $this->assertStringNotContainsString(self::KEY, $kept, 'The session holds neither the key nor its picture.');
        $this->assertStringNotContainsString(base64_encode(self::IMAGE), $kept);
    }

    public function test_set_up_taken_by_another_key_is_said_as_the_notice_with_the_pieces_name(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.endDemonstration', 'access.hardware.installRelease', 'access.hardware.startDemonstration', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $id = A::id('new');
        $this->api->answer('GET', '/api/v1/hardware/'.$id, 200, $this->piece('new', 'New reader', 'notSetUp'));
        $this->api->answer('POST', '/api/v1/integrationKeys', 409, A::refusal('takenByAnother', 'This hardware already holds a working key. Replace or revoke that key instead.', ['hardwareId' => 'This hardware already holds a working key. Replace or revoke that key instead.']));

        $this->from('/admin/hardware')->post('/admin/hardware/'.$id.'/key')->assertRedirect('/admin/hardware');
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list($this->pieces()));
        $page = (string) $this->get('/admin/hardware')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#data-code="takenByAnother" data-mh-notice\s*>.*?New reader: This hardware already holds a working key\. Replace or revoke that key instead\.#s', $page);
        $this->assertStringNotContainsString('already holds a working key', InPlace::part($page, ListHardware::LIST), 'Nothing of it is drawn in the list, which reads itself again.');
        $this->assertStringNotContainsString('mhk_', $page);
    }

    public function test_set_up_is_drawn_disabled_while_the_building_network_is_empty(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.endDemonstration', 'access.hardware.installRelease', 'access.hardware.startDemonstration', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace', 'system.setting.view']);
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list([$this->piece('new', 'New reader', 'notSetUp')]));
        $this->api->answer('GET', '/api/v1/settings/'.ListHardware::BUILDING_NETWORK, 200, self::buildingNetwork([]));

        $page = $this->get('/admin/hardware')->assertOk();

        self::assertDisabledWith($page, 'setUpHardware', ListHardware::NO_BUILDING_NETWORK);

        $this->api->forgetAnswers();
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list([$this->piece('new', 'New reader', 'notSetUp')]));
        $this->api->answer('GET', '/api/v1/settings/'.ListHardware::BUILDING_NETWORK, 200, self::buildingNetwork(['192.0.2.0/24']));
        $this->assertMatchesRegularExpression('#action="http://localhost/admin/hardware/'.A::id('new').'/key" data-mh-page#', (string) $this->get('/admin/hardware')->assertOk()->getContent(), 'Set up is offered once the building network is set.');
    }

    public function test_set_up_is_drawn_disabled_without_the_permission_to_make_keys_and_the_setting_is_not_read_without_the_permission_to_read_it(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.endDemonstration', 'access.hardware.installRelease', 'access.hardware.startDemonstration', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list([$this->piece('new', 'New reader', 'notSetUp')]));

        self::assertDisabledWith($this->get('/admin/hardware')->assertOk(), 'setUpHardware', ListHardware::MAKE_KEYS_NOT_HELD);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/settings/'.ListHardware::BUILDING_NETWORK));
    }

    public function test_replace_key_shows_the_new_key_once_headed_set_up_again(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.endDemonstration', 'access.hardware.installRelease', 'access.hardware.startDemonstration', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete', 'system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $this->api->answer('POST', '/api/v1/integrationKeys/'.A::id('frontKey').'/replace', 201, $this->made('front', 'Front door'));

        $answer = $this->from('/admin/hardware')->post('/admin/hardware/'.A::id('front').'/keys/'.A::id('frontKey').'/replacements');

        $answer->assertStatus(201)->assertSee('>Set up Front door again</h1>', false)->assertSee('value="'.self::KEY.'" readonly', false)->assertSee('value="'.self::SERVER.'" readonly', false);
        $answer->assertSee('src="data:image/svg+xml;base64,'.base64_encode(self::IMAGE).'"', false);
        $this->assertArrayNotHasKey('Idempotency-Key', $this->api->callsTo('POST', '/api/v1/integrationKeys/'.A::id('frontKey').'/replace')[0]['headers']);
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list($this->pieces()));
        $this->assertMatchesRegularExpression('#<form class="mh-modal__form" method="post" action="http://localhost/admin/hardware/'.A::id('front').'/keys/'.A::id('frontKey').'/replacements" data-mh-page(="")?>#', (string) $this->get('/admin/hardware')->getContent(), 'Replace key shows its key once, on a page, and names no part.');
    }

    public function test_revoke_keys_box_reads_the_key_for_its_tag_and_its_save_redraws_the_row_revoked(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.endDemonstration', 'access.hardware.installRelease', 'access.hardware.startDemonstration', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete', 'system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $front = A::id('front');
        $key = A::id('frontKey');
        $this->api->answer('GET', '/api/v1/integrationKeys/'.$key, 200, ['etag' => '"r00000000000000000000000000000abc"', 'hardware' => $this->keyHardware('front', 'Front door')] + A::integrationKey('frontKey', 'Front door reader', ['access.access.check', 'access.toolSession.end']));

        $box = $this->get('/admin/hardware/'.$front.'/keys/'.$key.'/revoke')->assertOk();

        $box->assertSee('Revoke Front door&#039;s key?', false)->assertSee('It stops working at once.');
        $box->assertSee('<input type="hidden" name="etag" value="'.e('"r00000000000000000000000000000abc"').'">', false)->assertSee('name="_method" value="DELETE"', false);
        $this->api->answer('DELETE', '/api/v1/integrationKeys/'.$key, 200, ['hardware' => $this->keyHardware('front', 'Front door')] + A::integrationKey('frontKey', 'Front door reader', ['access.access.check', 'access.toolSession.end'], revokedAt: A::MOMENT));

        $this->call('DELETE', '/admin/hardware/'.$front.'/keys/'.$key, ['etag' => '"r00000000000000000000000000000abc"'], [], [], InPlace::fromModal('http://localhost/admin/hardware'))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost/admin/hardware');
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list([$this->piece('front', 'Front door', 'revoked')]));
        $page = $this->get('/admin/hardware', InPlace::read(ListHardware::LIST))->assertOk();

        $this->assertSame('"r00000000000000000000000000000abc"', $this->api->callsTo('DELETE', '/api/v1/integrationKeys/'.$key)[0]['headers']['If-Match'] ?? null);
        $page->assertSee('data-mh-notice data-testid="done">Front door&#039;s key is revoked. It stopped working at once. Set it up again to bring it back.</div>', false);
        $list = InPlace::part((string) $page->getContent(), ListHardware::LIST);
        $this->assertStringContainsString('data-testid="setUpHardware"', $list, 'A piece revoked is offered Set up again.');
        $this->assertStringNotContainsString('data-testid="revokeHardwareKey"', $list);
    }

    public function test_revoke_key_sent_with_a_stale_tag_draws_the_box_again_with_the_refusal(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.endDemonstration', 'access.hardware.installRelease', 'access.hardware.startDemonstration', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete', 'system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $front = A::id('front');
        $key = A::id('frontKey');
        $drawn = '"r00000000000000000000000000000abc"';
        $this->api->answer('GET', '/api/v1/integrationKeys/'.$key, 200, ['etag' => $drawn, 'hardware' => $this->keyHardware('front', 'Front door')] + A::integrationKey('frontKey', 'Front door reader', ['access.access.check', 'access.toolSession.end']));
        $this->api->answer('DELETE', '/api/v1/integrationKeys/'.$key, 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->answer('GET', '/api/v1/integrationKeys/'.$key, 200, ['etag' => '"r0000000000000000000000000000beef"', 'hardware' => $this->keyHardware('front', 'Front door')] + A::integrationKey('frontKey', 'Front door reader', ['access.access.check', 'access.toolSession.end']));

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
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.endDemonstration', 'access.hardware.installRelease', 'access.hardware.startDemonstration', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);
        $id = A::id('front');
        $this->api->answer('DELETE', '/api/v1/hardware/'.$id, 200, $this->piece('front', 'Front door', 'retired'));

        $this->from('/admin/hardware')->delete('/admin/hardware/'.$id, ['etag' => self::TAG])->assertRedirect('/admin/hardware')->assertSessionHas(AdminFeedback::DONE, 'Front door was deleted. It works no more.');
    }

    public function test_the_screen_column_says_a_wall_displays_layout_in_words_and_none_for_an_empty_one(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view']);
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list([
            $this->wallDisplay('whosHere'),
            ['id' => A::id('hall'), 'name' => 'Hall display'] + $this->wallDisplay('upcomingEvents'),
            ['id' => A::id('spare'), 'name' => 'Spare display'] + $this->wallDisplay(''),
            $this->piece('mill', 'Mill'),
        ]));

        $list = InPlace::part((string) $this->get('/admin/hardware')->assertOk()->getContent(), ListHardware::LIST);

        foreach (["Who's here", 'Upcoming events', 'None', 'Default'] as $words) {
            $this->assertStringContainsString('data-testid="hardwareScreen" data-label="Screen">'.$words.'</td>', $list);
        }
    }

    public function test_starting_a_demonstration_asks_for_the_reauthentication_and_ending_one_asks_none(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.endDemonstration', 'access.hardware.installRelease', 'access.hardware.startDemonstration', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);
        $id = A::id('front');
        $this->api->answer('GET', '/api/v1/hardware/'.$id, 200, $this->piece('front', 'Front door'));
        $this->get('/admin/hardware/'.$id.'/demonstration')->assertSeeInOrder(['Front door', 'Laser cutter', 'Another demonstration', 'Until']);
        $done = ['demonstration' => ['name' => 'laserFree', 'endsAt' => $this->at('+2 hours')]] + $this->piece('front', 'Front door');

        $answer = $this->sendThroughReauthentication('POST', '/api/v1/hardware/'.$id.'/startDemonstration', 200, $done, '/admin/hardware/'.$id.'/demonstration', 'PUT', '/admin/hardware/'.$id.'/demonstration', ['choice' => 'laserFree', 'otherName' => '', 'endsAt' => '', 'etag' => self::TAG], 'startHardwareDemonstration', ['hardwareId' => $id]);

        $answer->assertRedirect('/admin/hardware')->assertSessionHas(AdminFeedback::DONE, 'Front door is showing the demonstration Laser cutter. It lets nobody in until the demonstration ends.');
        $this->assertSame(['name' => 'laserFree'], $this->api->callsTo('POST', '/api/v1/hardware/'.$id.'/startDemonstration')[1]['body']);
        $this->api->answer('POST', '/api/v1/hardware/'.$id.'/endDemonstration', 200, $this->piece('front', 'Front door'));
        $this->from('/admin/hardware')->delete('/admin/hardware/'.$id.'/demonstration', ['etag' => self::TAG])->assertRedirect('/admin/hardware')->assertSessionHas(AdminFeedback::DONE, 'Front door is back in use. Its next scan is checked as usual.');
        $this->assertSame([], array_slice($this->api->callsTo('POST', '/api/v1/frontendReauthentications'), 1));
    }

    public function test_a_set_up_pieces_row_names_its_key_with_a_link_and_its_networks(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'system.integrationKey.view']);
        $shown = $this->pieces()[0]['key'];
        $this->assertIsArray($shown);
        $own = ['id' => A::id('laser'), 'name' => 'Laser 1', 'key' => ['id' => A::id('laserKey'), 'name' => 'Laser 1 reader', 'allowedNetworks' => ['buildingNetwork' => true, 'ranges' => ['198.51.100.0/24']]] + $shown] + $this->piece('laser', 'Laser 1');
        $anywhere = ['id' => A::id('mill'), 'name' => 'Mill', 'key' => ['id' => A::id('millKey'), 'name' => 'Mill reader', 'allowedNetworks' => null] + $shown] + $this->piece('mill', 'Mill');
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list([$this->pieces()[0], $own, $anywhere, $this->piece('new', 'New reader', 'notSetUp')]));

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
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.endDemonstration', 'access.hardware.installRelease', 'access.hardware.startDemonstration', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete', 'system.integrationKey.view']);
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list([$this->pieces()[0]]));

        $page = $this->get('/admin/hardware')->assertOk();

        self::assertDisabledWith($page, 'replaceHardwareKey', ListHardware::MANAGE_KEYS_NOT_HELD);
        self::assertDisabledWith($page, 'revokeHardwareKey', ListHardware::MANAGE_KEYS_NOT_HELD);
    }

    public function test_delete_in_place_through_the_dialog_is_carried_out_once_and_a_refusal_after_it_is_said_as_the_notice(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.endDemonstration', 'access.hardware.installRelease', 'access.hardware.startDemonstration', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);
        $this->api->answer('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());
        $this->api->answer('POST', '/api/v1/frontendReauthentications/'.A::id('reauthentication').'/answers', 204, null);

        $page = $this->retireThroughTheDialog('front', 200, $this->piece('front', 'Front door', 'retired'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">Front door was deleted. It works no more.</div>', $page);

        $page = $this->retireThroughTheDialog('laser', 404, A::refusal('notFound', 'This hardware is in use. Try again when it is idle.'));
        $this->assertMatchesRegularExpression('#data-mh-notice\s*>.*?Laser 1: This hardware is in use\. Try again when it is idle\.#s', $page, 'A refusal after the dialog is said as the notice.');
        $this->assertStringNotContainsString('This hardware is in use.', InPlace::part($page, ListHardware::LIST));
    }

    public function test_delete_in_place_redraws_the_list_without_the_pieces_controls_and_says_so(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.endDemonstration', 'access.hardware.installRelease', 'access.hardware.startDemonstration', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);
        $id = A::id('front');
        $this->api->answer('DELETE', '/api/v1/hardware/'.$id, 200, $this->piece('front', 'Front door', 'retired'));

        $list = $this->pressInPlace('DELETE', '/admin/hardware/'.$id, [$this->piece('front', 'Front door', 'retired')], 'Front door was deleted. It works no more.');

        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/hardware/'.$id));

        $this->assertStringNotContainsString('data-testid="retireHardware"', $list, 'A piece deleted offers nothing more.');
    }

    public function test_ending_a_demonstration_in_place_redraws_the_list_with_no_demonstration_and_says_so(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.endDemonstration', 'access.hardware.installRelease', 'access.hardware.startDemonstration', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);
        $id = A::id('laser');
        $this->api->answer('POST', '/api/v1/hardware/'.$id.'/endDemonstration', 200, $this->piece('laser', 'Laser 1'));

        $list = $this->pressInPlace('DELETE', '/admin/hardware/'.$id.'/demonstration', [$this->piece('laser', 'Laser 1')], 'Laser 1 is back in use. Its next scan is checked as usual.');

        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/hardware/'.$id.'/endDemonstration'));

        $this->assertStringNotContainsString('data-testid="hardwareInDemonstration"', $list);
        $this->assertStringNotContainsString('data-testid="endDemonstration"', $list);
    }

    public function test_a_refused_press_on_a_row_is_said_as_the_notice_with_the_pieces_name_and_not_drawn_in_the_list_that_reads_itself_again(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.endDemonstration', 'access.hardware.installRelease', 'access.hardware.startDemonstration', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);
        $front = A::id('front');
        $laser = A::id('laser');
        $presses = [
            ['DELETE', '/api/v1/hardware/'.$front, '/admin/hardware/'.$front, 'Front door'],
            ['POST', '/api/v1/hardware/'.$laser.'/endDemonstration', '/admin/hardware/'.$laser.'/demonstration', 'Laser 1'],
        ];
        foreach ($presses as [$method, $api, $path, $name]) {
            $this->api->answer($method, $api, 404, A::refusal('notFound', 'This hardware is in use. Try again when it is idle.'));

            $this->call('DELETE', $path, ['etag' => self::TAG], [], [], InPlace::pressed(ListHardware::LIST, 'http://localhost/admin/hardware'))->assertRedirect('/admin/hardware');
            $this->api->answer('GET', '/api/v1/hardware', 200, A::list($this->pieces()));
            $page = (string) $this->get('/admin/hardware', InPlace::read(ListHardware::LIST))->assertOk()->getContent();

            $this->assertMatchesRegularExpression('#role="alert" data-testid="refusal" data-code="notFound" data-mh-notice\s*>.*?'.preg_quote($name.': This hardware is in use. Try again when it is idle.', '#').'#s', $page, 'It is said as the notice, naming the piece.');
            $this->assertStringNotContainsString('This hardware is in use.', InPlace::part($page, ListHardware::LIST), 'Nothing of it is drawn in the list, which reads itself again.');
            $this->assertSame(1, substr_count($page, 'This hardware is in use.'));
        }
    }

    public function test_each_row_carries_the_moment_its_piece_was_last_seen_and_a_read_of_the_list_draws_the_later_one(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view']);
        $earlier = $this->now->modify('-8 seconds');
        $later = $this->now->modify('-1 second');
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list([['lastSeenAt' => $this->at('-8 seconds')] + $this->piece('front', 'Front door'), $this->piece('mill', 'Mill')]));
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list([['lastSeenAt' => $this->at('-1 second')] + $this->piece('front', 'Front door'), $this->piece('mill', 'Mill')]));

        $html = (string) $this->get('/admin/hardware')->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="hardwareRow" data-mh-heartbeat="'.A::id('front').'" data-mh-heartbeat-at="'.$earlier->getTimestamp().'"', $html, 'The row carries the moment its piece was last seen, in seconds.');
        $this->assertStringContainsString('data-testid="hardwareRow" data-mh-heartbeat="'.A::id('mill').'" data-mh-heartbeat-at=""', $html, 'A piece never seen carries no moment.');
        $this->assertSame(2, substr_count($html, 'class="badge me-1 mh-heartbeat-mark bg-success" aria-hidden="true"'), 'The dot beside each status is the mark, hidden from a screen reader.');
        $this->assertStringNotContainsString('mh-heartbeat--beat', $html, 'The page is drawn with every mark still.');

        $part = InPlace::part((string) $this->get('/admin/hardware', InPlace::read(ListHardware::LIST))->assertOk()->getContent(), ListHardware::LIST);

        $this->assertStringContainsString('data-mh-heartbeat="'.A::id('front').'" data-mh-heartbeat-at="'.$later->getTimestamp().'"', $part, 'The list read again carries the later moment, for the script to compare.');
    }

    public function test_the_lists_script_makes_a_row_seen_again_beat_and_leaves_one_seen_at_the_same_moment_still(): void
    {
        $parts = (string) file_get_contents(public_path('assets/parts.js'));
        $styles = (string) file_get_contents(public_path('assets/app.css'));

        $this->assertMatchesRegularExpression('/const seen = heartbeatsIn\(here\);\s*here\.replaceChildren\(.*\);\s*beat\(here, seen\);/', $parts, 'A part redrawn is compared with the moments it was drawn with before.');
        $this->assertStringContainsString('const seenAgain = (drawnBefore, was, now) => drawnBefore && now !== null && (was === null || now > was);', $parts, 'A later moment beats; the same moment, none now, or a row not drawn before does not.');
        $this->assertStringContainsString('element.classList.toggle(BEAT, seenAgain(before.has(thing), before.get(thing) ?? null, seenAt(element)));', $parts, 'A row not seen again is left still at each redraw.');
        $this->assertStringContainsString("const BEAT = 'mh-heartbeat--beat';", $parts);
        $this->assertDoesNotMatchRegularExpression('/heartbeat[^\n]*(?:localStorage|sessionStorage)|(?:localStorage|sessionStorage)[^\n]*heartbeat/i', $parts, 'Nothing of it is kept in the browser.');
        $this->assertStringContainsString(".mh-heartbeat--beat .mh-heartbeat-mark {\n    animation: mh-heartbeat 0.7s ease-out 1;\n}", $styles, 'It beats once.');
        $this->assertMatchesRegularExpression('/@media \(prefers-reduced-motion: reduce\) \{\s*\.mh-heartbeat--beat \.mh-heartbeat-mark \{\s*animation: none;\s*outline: 2px solid currentColor;/', $styles, 'With reduced motion it changes without moving.');
    }

    public function test_each_modal_of_the_hardware_page_names_the_list_and_its_save_redraws_it_in_place(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.endDemonstration', 'access.hardware.installRelease', 'access.hardware.startDemonstration', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete', 'system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $id = A::id('front');
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list($this->pieces()));
        $page = (string) $this->get('/admin/hardware')->assertOk()->getContent();
        foreach (['editHardware' => '/edit', 'startDemonstration' => '/demonstration'] as $testid => $form) {
            $this->assertStringContainsString('href="http://localhost/admin/hardware/'.$id.$form.'" data-mh-modal="" data-mh-target="'.ListHardware::LIST.'" data-testid="'.$testid.'"', $page);
        }
        $this->assertMatchesRegularExpression('#<form class="mh-modal__form" method="post" action="http://localhost/admin/hardware/'.$id.'" data-mh-target="'.ListHardware::LIST.'"\s*>#', $page, 'Delete keeps its "are you sure", and names the list.');
        $this->assertStringContainsString('href="http://localhost/admin/hardware/new" data-mh-modal data-mh-target="'.ListHardware::LIST.'" data-testid="addHardware"', $page, 'Add hardware redraws the list.');
        $this->assertStringContainsString('href="http://localhost/admin/hardware/'.$id.'/keys/'.A::id('frontKey').'/revoke" data-mh-modal="" data-mh-target="'.ListHardware::LIST.'" data-testid="revokeHardwareKey"', $page, 'Revoke key opens its box and redraws the list.');
        $this->assertMatchesRegularExpression('#<form class="mh-modal__form" method="post" action="http://localhost/admin/hardware/'.A::id('new').'/key" data-mh-page(="")?>#', $page, 'Set up shows its key once, on a page, and names no part.');

        $this->api->answer('PUT', '/api/v1/hardware/'.$id.'/screen', 200, ['screen' => ['layout' => 'welcome', 'values' => new \stdClass]] + $this->piece('front', 'Front door'));
        $this->call('PATCH', '/admin/hardware/'.$id, ['name' => 'Front door', ChangeHardware::DRAWN_NAME => 'Front door', 'layout' => 'welcome', ChangeHardware::DRAWN_SCREEN => ChangeHardware::screenDrawn('', []), 'etag' => self::TAG], [], [], InPlace::fromModal('http://localhost/admin/hardware'))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost/admin/hardware');
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list([['screen' => ['layout' => 'welcome', 'values' => new \stdClass]] + $this->piece('front', 'Front door')]));

        $after = $this->get('/admin/hardware', InPlace::read(ListHardware::LIST))->assertOk();

        $this->assertStringContainsString('data-testid="hardwareScreen" data-label="Screen">welcome</td>', InPlace::part((string) $after->getContent(), ListHardware::LIST));
        $after->assertSee('data-mh-notice data-testid="done">Front door was changed.</div>', false);
    }

    public function test_the_reads_column_says_each_type_the_server_answers_in_words_in_its_order(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view']);
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list([['credentialTypes' => ['badge', 'classPass', 'accessCard']] + $this->piece('front', 'Front door'), ['credentialTypes' => ['accessCard']] + $this->piece('mill', 'Mill')]));

        $list = InPlace::part((string) $this->get('/admin/hardware')->assertOk()->getContent(), ListHardware::LIST);

        $this->assertStringContainsString('data-testid="hardwareReads" data-label="Reads">Badge, Class pass, Access card</td>', $list);
        $this->assertStringContainsString('data-testid="hardwareReads" data-label="Reads">Access card</td>', $list);
    }

    public function test_a_viewer_is_drawn_each_change_disabled_inside_the_list(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view']);
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list($this->pieces()));

        $list = InPlace::part((string) $this->get('/admin/hardware', InPlace::read(ListHardware::LIST))->assertOk()->getContent(), ListHardware::LIST);

        $part = HTMLDocument::createFromString($list, LIBXML_NOERROR);
        foreach (['editHardware', 'retireHardware'] as $testid) {
            $control = $part->querySelector('[data-testid="'.$testid.'"]');
            $this->assertNotNull($control, $testid.' is drawn in the list.');
            $this->assertSame('BUTTON', $control->tagName);
            $this->assertTrue($control->hasAttribute('disabled'), $testid.' is disabled.');
            $this->assertSame(NoPermission::WORDS, $control->getAttribute('title'));
        }
    }

    public function test_the_releases_card_stands_under_the_list_with_add_release_in_its_head_and_each_release_with_delete(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.endDemonstration', 'access.hardware.installRelease', 'access.hardware.startDemonstration', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list($this->pieces()));
        $this->api->answer('GET', '/api/v1/hardwareReleases', 200, A::list([$this->release('r5', '0.5.0', inUse: true), ['uploadedBy' => null, 'uploadedByIntegrationKeyId' => A::id('uploadKey')] + $this->release('r4', '0.4.0')]));

        $page = (string) $this->get('/admin/hardware')->assertOk()->getContent();

        $this->assertLessThan(strpos($page, 'id="'.ListHardware::RELEASES.'"'), strpos($page, 'id="'.ListHardware::LIST.'"'), 'The card stands under the list.');
        $card = InPlace::part($page, ListHardware::RELEASES);
        $this->assertStringNotContainsString('data-mh-read-again', $card, 'No read redraws the card, so a file chosen stays.');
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
        $this->assertSeeInOrderIn($card, ['Version', 'Type', 'Size', 'Uploaded', 'Uploaded by', '0.5.0', 'Installed', 'Reader', '4.2 MB', app(OrganizationTime::class)->show(new \DateTimeImmutable($this->at('-2 days'))), 'Sample Admin', 'Delete release 0.5.0?', '0.4.0', 'Reader', 'An API key', 'Delete release 0.4.0?']);
        $this->assertSame(1, substr_count($card, 'Installed'), 'Only the release a reader runs is marked.');
        $this->assertMatchesRegularExpression('#<form class="mh-modal__form" method="post" action="http://localhost/admin/hardware/releases/'.A::id('r4').'" data-mh-target="'.ListHardware::RELEASE_PARTS.'"\s*>#', $card, 'Delete asks its question and redraws the card, the list and the head.');
    }

    public function test_with_no_release_the_card_says_so_update_all_is_disabled_until_one_reader_runs_one_and_update_until_one_is_uploaded(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.endDemonstration', 'access.hardware.installRelease', 'access.hardware.startDemonstration', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list($this->pieces()));

        $page = $this->get('/admin/hardware')->assertOk();

        $this->assertStringContainsString('No releases yet.', InPlace::part((string) $page->getContent(), ListHardware::RELEASES));
        self::assertDisabledWith($page, 'updateAll', ListHardware::UPDATE_ONE_FIRST);
        self::assertDisabledWith($page, 'updateHardware', ListHardware::UPLOAD_FIRST);
        $this->api->answer('GET', '/api/v1/hardwareReleases', 200, A::list([$this->release('r5', '0.5.0')]));

        $uploaded = (string) $this->get('/admin/hardware')->assertOk()->getContent();

        $this->assertStringContainsString('href="http://localhost/admin/hardware/'.A::id('front').'/release" data-mh-modal="" data-mh-target="'.ListHardware::ORDER_PARTS.'" data-testid="updateHardware"', $uploaded, 'Update opens its form once a release of its type is on file.');
        $this->assertSame(3, substr_count($uploaded, 'data-testid="updateHardware"'), 'Update is offered for each reader that holds a working key.');
        InPlace::assertDisabledIn(InPlace::part($uploaded, ListHardware::HEAD), 'updateAll', ListHardware::UPDATE_ONE_FIRST);
    }

    public function test_upload_sends_the_program_as_the_body_at_its_type_and_version_and_redraws_the_card_in_place(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.endDemonstration', 'access.hardware.installRelease', 'access.hardware.startDemonstration', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);
        $bytes = "\x7fELF\x02\x01\x01program";
        $this->api->answer('PUT', '/api/v1/hardwareTypes/reader/releases/0.5.0', 200, $this->release('r5', '0.5.0'));

        $this->call('POST', '/admin/hardware/releases', ['type' => 'reader', 'version' => '0.5.0'], [], ['program' => UploadedFile::fake()->createWithContent('makerhome-reader', $bytes)], InPlace::fromModal('http://localhost/admin/hardware'))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost/admin/hardware');

        $sent = $this->api->callsTo('PUT', '/api/v1/hardwareTypes/reader/releases/0.5.0');
        $this->assertCount(1, $sent);
        $this->assertSame($bytes, $sent[0]['body'], 'The program is the body of the call, as it came.');
        $this->assertSame('application/octet-stream', $sent[0]['headers']['Content-Type'] ?? null);
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list($this->pieces()));
        $this->api->answer('GET', '/api/v1/hardwareReleases', 200, A::list([$this->release('r5', '0.5.0')]));
        $after = $this->get('/admin/hardware', InPlace::read(ListHardware::RELEASE_PARTS))->assertOk();
        $after->assertSee('data-mh-notice data-testid="done">Release 0.5.0 was uploaded.</div>', false);
        $parts = InPlace::parts((string) $after->getContent(), ListHardware::RELEASE_PARTS);
        $this->assertStringContainsString('0.5.0', $parts[ListHardware::RELEASES]);
    }

    public function test_a_refused_upload_is_drawn_again_in_the_form_with_its_type_and_version_kept_and_one_with_no_file_sends_nothing(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.endDemonstration', 'access.hardware.installRelease', 'access.hardware.startDemonstration', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);
        $this->api->answer('PUT', '/api/v1/hardwareTypes/reader/releases/0.5.0', 422, A::refusal('fileRefused', 'That file is not a program this hardware runs.'));
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list($this->pieces()));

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
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.endDemonstration', 'access.hardware.installRelease', 'access.hardware.startDemonstration', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);
        $path = '/api/v1/hardwareReleases/'.A::id('r5');
        $this->api->answer('DELETE', $path, 422, A::refusal('stillInUse', 'A reader runs this release. Update it to another first.'));
        $this->api->answer('DELETE', $path, 204, null);
        $this->api->answer('GET', '/api/v1/hardwareReleases', 200, A::list([$this->release('r5', '0.5.0', inUse: true)]));
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list($this->pieces()));

        $this->call('DELETE', '/admin/hardware/releases/'.A::id('r5'), [], [], [], InPlace::pressed(ListHardware::RELEASE_PARTS, 'http://localhost/admin/hardware'))->assertRedirect('/admin/hardware');
        $card = InPlace::part((string) $this->get('/admin/hardware', InPlace::read(ListHardware::RELEASE_PARTS))->assertOk()->getContent(), ListHardware::RELEASES);
        $this->assertStringContainsString('A reader runs this release. Update it to another first.', $card);

        $this->call('DELETE', '/admin/hardware/releases/'.A::id('r5'), [], [], [], InPlace::pressed(ListHardware::RELEASE_PARTS, 'http://localhost/admin/hardware'))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost/admin/hardware');
        $this->assertCount(2, $this->api->callsTo('DELETE', $path));
        $this->assertSame('The release was deleted.', session(AdminFeedback::DONE));
    }

    public function test_update_offers_the_releases_of_its_type_the_highest_chosen_marks_going_back_and_sends_the_version_it_showed(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.endDemonstration', 'access.hardware.installRelease', 'access.hardware.startDemonstration', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);
        $id = A::id('front');
        $this->api->answer('GET', '/api/v1/hardware/'.$id, 200, $this->stating('front', 'Front door', '0.5.0'));
        $this->api->answer('GET', '/api/v1/hardwareReleases', 200, A::list([$this->release('r4', '0.4.0'), $this->release('r6', '0.6.0'), $this->release('r5', '0.5.0', inUse: true)]));

        $form = $this->get('/admin/hardware/'.$id.'/release')->assertOk();

        $this->assertSame(['type' => 'reader', 'limit' => '200'], $this->api->callsTo('GET', '/api/v1/hardwareReleases')[0]['query'], 'It reads the releases of its type.');
        $form->assertSee('Install update on Front door')->assertSee('It runs 0.5.0 now.')->assertSee('<label class="form-label" for="updateVersion">Version</label>', false);
        $form->assertSeeInOrder(['<option value="'.A::id('r6').'" selected>0.6.0</option>', '0.5.0 (it runs this now)', '0.4.0 (goes back from 0.5.0)'], false);
        $form->assertSee('<input type="hidden" name="softwareVersion" value="0.5.0">', false)->assertSee('>Install</button>', false)->assertSee('Cancel');
        $this->api->answer('POST', '/api/v1/hardware/'.$id.'/installRelease', 200, ['release' => ['version' => '0.6.0', 'orderedAt' => $this->at('-0 seconds')]] + $this->stating('front', 'Front door', '0.5.0'));

        $this->call('PUT', '/admin/hardware/'.$id.'/release', ['releaseId' => A::id('r6'), 'softwareVersion' => '0.5.0', 'etag' => self::TAG], [], [], InPlace::fromModal('http://localhost/admin/hardware'))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost/admin/hardware');

        $sent = $this->api->callsTo('POST', '/api/v1/hardware/'.$id.'/installRelease');
        $this->assertSame(['releaseId' => A::id('r6'), 'softwareVersion' => '0.5.0'], $sent[0]['body']);
        $this->assertSame(self::TAG, $sent[0]['headers']['If-Match'] ?? null);
        $this->assertSame('Update to 0.6.0 ordered for Front door.', session(AdminFeedback::DONE));
    }

    public function test_an_update_refused_as_changed_since_is_drawn_again_with_the_version_the_piece_states_now(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.endDemonstration', 'access.hardware.installRelease', 'access.hardware.startDemonstration', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);
        $id = A::id('front');
        $this->api->answer('POST', '/api/v1/hardware/'.$id.'/installRelease', 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->answer('GET', '/api/v1/hardware/'.$id, 200, $this->stating('front', 'Front door', '0.6.0'));
        $this->api->answer('GET', '/api/v1/hardwareReleases', 200, A::list([$this->release('r6', '0.6.0'), $this->release('r5', '0.5.0')]));

        $this->call('PUT', '/admin/hardware/'.$id.'/release', ['releaseId' => A::id('r5'), 'softwareVersion' => '0.4.0', 'etag' => self::TAG], [], [], InPlace::fromModal('http://localhost/admin/hardware'))
            ->assertRedirect('http://localhost/admin/hardware/'.$id.'/release');
        $form = $this->get('/admin/hardware/'.$id.'/release')->assertOk();

        $form->assertSeeInOrder(['Install update on Front door', 'It runs 0.6.0 now.', 'data-mh-modal-refusal', 'Someone changed this since you opened it.'], false);
        $form->assertSee('<option value="'.A::id('r5').'" selected>0.5.0 (goes back from 0.6.0)</option>', false)->assertSee('name="softwareVersion" value="0.6.0"', false);
    }

    public function test_update_all_offers_only_a_release_some_reader_runs_the_highest_chosen(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.endDemonstration', 'access.hardware.installRelease', 'access.hardware.startDemonstration', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list([$this->stating('front', 'Front door', '0.4.0'), ['lastSeenAt' => $this->at('-25 hours')] + $this->stating('stale', 'Shed door', '0.4.0', 'offline')]));
        $this->api->answer('GET', '/api/v1/hardwareReleases', 200, A::list([$this->release('r6', '0.6.0'), $this->release('r4', '0.4.0', inUse: true), $this->release('r5', '0.5.0', inUse: true)]));

        $page = (string) $this->get('/admin/hardware')->assertOk()->getContent();
        $this->assertStringContainsString('href="http://localhost/admin/hardware/updates" data-mh-modal="" data-mh-target="'.ListHardware::ORDER_PARTS.'" data-testid="updateAll"', InPlace::part($page, ListHardware::HEAD));
        $this->assertLessThan(strpos($page, 'data-testid="addHardware"'), strpos($page, 'data-testid="updateAll"'), 'Update all stands beside Add hardware, which stays last.');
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
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.endDemonstration', 'access.hardware.installRelease', 'access.hardware.startDemonstration', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);
        $this->api->answer('GET', '/api/v1/hardwareReleases', 200, A::list([$this->release('r5', '0.5.0', inUse: true)]));
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list([
            $this->stating('front', 'Front door', '0.4.0'),
            ['software' => null] + $this->stating('back', 'Back door', null),
            $this->stating('high', 'Bench reader', '0.6.0'),
            $this->stating('same', 'Shop door', '0.5'),
            ['lastSeenAt' => $this->at('-25 hours')] + $this->stating('stale', 'Shed door', '0.4.0', 'offline'),
            $this->stating('new', 'New reader', null, 'notSetUp'),
            ['type' => 'wallDisplay'] + $this->stating('wall', 'Lobby screen', '0.4.0'),
        ]));
        foreach (['front', 'back'] as $word) {
            $this->api->answer('POST', '/api/v1/hardware/'.A::id($word).'/installRelease', 200, $this->stating($word, 'Ordered', '0.4.0'));
        }

        $drawn = ['front' => '0.4.0', 'back' => null, 'high' => '0.6.0', 'same' => '0.5', 'stale' => '0.4.0', 'wall' => '0.4.0'];
        $this->call('POST', '/admin/hardware/updates', $this->updateAllForm($drawn), [], [], InPlace::fromModal('http://localhost/admin/hardware'))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost/admin/hardware');

        $this->assertSame(['releaseId' => A::id('r5'), 'softwareVersion' => '0.4.0'], $this->api->callsTo('POST', '/api/v1/hardware/'.A::id('front').'/installRelease')[0]['body']);
        $this->assertSame(['releaseId' => A::id('r5'), 'softwareVersion' => null], $this->api->callsTo('POST', '/api/v1/hardware/'.A::id('back').'/installRelease')[0]['body']);
        $this->assertSame('"rf00000000000000000000000000000f1"', $this->api->callsTo('POST', '/api/v1/hardware/'.A::id('front').'/installRelease')[0]['headers']['If-Match'] ?? null, 'Each order carries the tag the form was drawn with for its piece.');
        foreach (['high', 'same', 'stale', 'new', 'wall'] as $word) {
            $this->assertSame([], $this->api->callsTo('POST', '/api/v1/hardware/'.A::id($word).'/installRelease'), $word.' is not ordered.');
        }
        $this->assertSame('Update ordered for 2 readers. 1 left out: it runs a higher version. Update it on its row to go back. 1 already runs 0.5.0.', session(AdminFeedback::DONE));
    }

    public function test_update_all_says_how_many_were_refused_with_the_first_refusal_in_the_form_which_stays_open(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.endDemonstration', 'access.hardware.installRelease', 'access.hardware.startDemonstration', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);
        $this->api->answer('GET', '/api/v1/hardwareReleases', 200, A::list([$this->release('r5', '0.5.0', inUse: true)]));
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list([$this->stating('front', 'Front door', '0.4.0'), $this->stating('back', 'Back door', '0.4.1'), $this->stating('side', 'Side door', '0.4.0')]));
        $this->api->answer('POST', '/api/v1/hardware/'.A::id('front').'/installRelease', 200, $this->stating('front', 'Front door', '0.4.0'));
        $this->api->answer('POST', '/api/v1/hardware/'.A::id('back').'/installRelease', 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->answer('POST', '/api/v1/hardware/'.A::id('side').'/installRelease', 422, A::refusal('unknownReference', 'That release is gone. Choose another.'));

        $this->call('POST', '/admin/hardware/updates', $this->updateAllForm(['front' => '0.4.0', 'back' => '0.4.0', 'side' => '0.4.0']), [], [], InPlace::fromModal('http://localhost/admin/hardware'))
            ->assertRedirect('http://localhost/admin/hardware/updates');

        $this->assertSame(['releaseId' => A::id('r5'), 'softwareVersion' => '0.4.0'], $this->api->callsTo('POST', '/api/v1/hardware/'.A::id('back').'/installRelease')[0]['body'], 'The order is held to the version the form showed.');
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/hardware/'.A::id('back').'/installRelease'), 'An order changed since is made again from the form opened again.');
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list([$this->stating('front', 'Front door', '0.4.0')]));
        $form = $this->get('/admin/hardware/updates')->assertOk();
        $form->assertSeeInOrder(['data-mh-modal-refusal', 'Update ordered for 1 of 3 readers. 2 refused. Back door: Someone changed this since you opened it.'], false);
    }

    public function test_the_version_column_says_an_update_pending_or_not_taken_and_the_status_column_each_fault_escaped_on_one_line(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view']);
        $ordered = $this->at('-10 minutes');
        $long = str_repeat('The latch did not answer. ', 12);
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list([
            ['release' => ['version' => '0.5.0', 'orderedAt' => $ordered], 'faults' => [['code' => 'latchStuck', 'part' => 'latch', 'text' => 'Latch <b>stuck</b>'], ['code' => 'latchSlow', 'part' => 'latch', 'text' => $long]], 'faultsReportedAt' => $this->at('-1 minute')] + $this->stating('front', 'Front door', '0.4.0'),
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
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list($this->pieces()));
        $this->api->answer('GET', '/api/v1/hardwareReleases', 200, A::list([$this->release('r5', '0.5.0', inUse: true)]));

        $page = $this->get('/admin/hardware')->assertOk();

        foreach (['deleteRelease', 'updateHardware', 'updateAll'] as $testid) {
            self::assertDisabledWith($page, $testid, ListHardware::MANAGE_NOT_HELD);
        }
        self::assertDisabledWith($page, 'addRelease', NoPermission::WORDS);
        $form = $this->get('/admin/hardware/releases/new')->assertOk();
        self::assertDisabledWith($form, 'modalSave', ListHardware::MANAGE_NOT_HELD);
        $form->assertSee('<fieldset disabled>', false);
    }

    public function test_a_read_of_the_list_redraws_the_version_and_status_columns_and_the_head_with_update_all(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.endDemonstration', 'access.hardware.installRelease', 'access.hardware.startDemonstration', 'access.hardwareRelease.edit', 'access.hardwareRelease.delete']);
        $this->api->answer('GET', '/api/v1/hardwareReleases', 200, A::list([$this->release('r5', '0.5.0', inUse: true)]));
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list([['release' => ['version' => '0.5.0', 'orderedAt' => $this->at('-1 minute')], 'faults' => [['code' => 'updateFailed', 'part' => 'update', 'text' => 'Download cut off']], 'faultsReportedAt' => $this->at('-5 seconds')] + $this->stating('front', 'Front door', '0.4.0')]));

        $read = (string) $this->get('/admin/hardware', InPlace::read(ListHardware::LIST.' '.ListHardware::HEAD))->assertOk()->getContent();

        $parts = InPlace::parts($read, ListHardware::LIST.' '.ListHardware::HEAD);
        $this->assertStringContainsString('Update pending', $parts[ListHardware::LIST]);
        $this->assertStringContainsString('Download cut off', $parts[ListHardware::LIST]);
        $this->assertStringContainsString('href="http://localhost/admin/hardware/updates"', $parts[ListHardware::HEAD], 'Each read redraws Update all as the pieces now stand.');
        $this->assertStringContainsString('data-mh-read-again="5" data-mh-target="'.ListHardware::HEAD.'"', $parts[ListHardware::LIST], 'The list names the head, so its read redraws both.');
    }

    /**
     * Delete a piece in place where the server first asks the person to confirm it is them: the press
     * sent as the script sends it, the page the script then goes to, which draws the dialog, and the
     * dialog answered. Holds that the press was sent once before the dialog and once after it, as made,
     * and never again.
     *
     * @param  string  $word  The word the piece's id is made from.
     * @param  int  $status  The status the press is answered with after the dialog.
     * @param  array<string, mixed>  $answer  That answer's body.
     * @return string The Hardware page drawn after the dialog's answer.
     */
    private function retireThroughTheDialog(string $word, int $status, array $answer): string
    {
        $id = A::id($word);
        $api = '/api/v1/hardware/'.$id;
        $this->api->answer('DELETE', $api, 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->answer('DELETE', $api, $status, $answer);

        $this->call('DELETE', '/admin/hardware/'.$id, ['etag' => self::TAG], [], [], InPlace::pressed(ListHardware::LIST, 'http://localhost/admin/hardware'))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, '/admin/hardware');
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list($this->pieces()));
        $this->get('/admin/hardware', InPlace::read(ListHardware::LIST))->assertOk()->assertSee('data-mh-confirm', false);
        $dialog = session(Reauthentications::DIALOG_KEY);
        $this->assertIsArray($dialog, 'The page the script goes to draws the dialog, kept for that load.');
        $state = $dialog['state'];
        $this->assertIsString($state);

        $this->from('http://localhost/admin/hardware')->call('DELETE', '/admin/hardware/'.$id, [Reauthentications::STATE_FIELD => $state, Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456'])
            ->assertRedirect('/admin/hardware');

        $sent = $this->api->callsTo('DELETE', $api);
        $this->assertCount(2, $sent, 'The press is sent once before the dialog and once after it, and never again.');
        $this->assertEquals($sent[0]['body'], $sent[1]['body'], 'After the dialog the press is sent as it was made.');
        $this->assertNull(session(Reauthentications::SESSION_KEY.'.'.$state), 'A waiting press is sent once.');
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list($this->pieces()));

        return (string) $this->get('/admin/hardware')->assertOk()->getContent();
    }

    /**
     * Send a press of the Hardware page as the script sends it, which is answered with the page itself,
     * then read the page as the script reads it: the list redrawn from the pieces given, and the done line
     * marked as the notice.
     *
     * @param  string  $method  The form's method.
     * @param  string  $path  The form's address.
     * @param  list<array<string, mixed>>  $pieces  The pieces the list answers after the press.
     * @param  string  $done  The sentence that says what was done.
     * @return string The list, as the page draws it.
     */
    private function pressInPlace(string $method, string $path, array $pieces, string $done): string
    {
        $this->call($method, $path, ['etag' => self::TAG], [], [], InPlace::pressed(ListHardware::LIST, 'http://localhost/admin/hardware'))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost/admin/hardware');
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list($pieces));
        $page = $this->get('/admin/hardware', InPlace::read(ListHardware::LIST))->assertOk();
        $page->assertSee('data-mh-notice data-testid="done">'.$done.'</div>', false);

        return InPlace::part((string) $page->getContent(), ListHardware::LIST);
    }

    /**
     * The pieces the list answers: two online, one of them never seen, the other with its key shown; one
     * offline in a demonstration; one not set up; one revoked; one retired.
     *
     * @return list<array<string, mixed>>
     */
    private function pieces(): array
    {
        return [
            ['lastSeenAt' => $this->at('-8 seconds'), 'software' => ['name' => 'makerhome-reader', 'version' => '1.4.0'], 'screen' => ['layout' => 'welcome', 'values' => new \stdClass],
                'key' => ['id' => A::id('frontKey'), 'etag' => '"r6a1f0c3e9b2d4a5f60718293a4b5c6d7"', 'publicId' => 'pubfront', 'name' => 'Front door reader', 'allowedNetworks' => ['buildingNetwork' => true, 'ranges' => []]]] + $this->piece('front', 'Front door'),
            ['lastSeenAt' => $this->at('-6 minutes'), 'demonstration' => ['name' => 'laserFree', 'endsAt' => $this->at('+1 hour')]] + $this->piece('laser', 'Laser 1', 'offline'),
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
            'etag' => '"r20fcd0d208b55b94bdcadd531e3c3dc7"', 'name' => $name, 'createdAt' => $this->at('-1 day'), 'type' => 'reader', 'credentialTypes' => ['badge', 'classPass'], 'location' => null, 'area' => null, 'inService' => true, 'outOfServiceReason' => null, 'state' => $state,
            'lastSeenAt' => null, 'software' => null, 'release' => null, 'releaseNotTaken' => null, 'faults' => [], 'faultsReportedAt' => null,
            'screen' => ['layout' => '', 'values' => new \stdClass], 'demonstration' => null, 'pointedAt' => null, 'session' => null, 'unlockedUntil' => null, 'key' => null, 'addedBy' => null,
        ];
    }

    /**
     * A wall display as the API answers it.
     *
     * @param  string  $layout  The layout it shows, or empty for none.
     * @return array<string, mixed>
     */
    private function wallDisplay(string $layout): array
    {
        return ['type' => 'wallDisplay', 'credentialTypes' => [], 'screen' => ['layout' => $layout, 'values' => new \stdClass]] + $this->piece('wall', 'Wall by the door');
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
            'key' => self::KEY, 'etag' => '"r7f3e2d1c0b9a8f7e6d5c4b3a29180706"', 'serverAddress' => self::SERVER, 'qrCode' => self::IMAGE,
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
        return ['key' => ListHardware::BUILDING_NETWORK, 'etag' => '"r5b4a39281706f5e4d3c2b1a098f7e6d5"', 'secret' => false, 'isSet' => $ranges !== [], 'type' => 'structured', 'keyed' => false, 'value' => $ranges, 'updatedAt' => null, 'default' => []];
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
        $this->api->answer('GET', '/api/v1/tools', 200, A::list([PlaceScreensTest::tool('spare', 'Spare saw'), PlaceScreensTest::tool('laser', 'Laser cutter', ['id' => A::id('wood'), 'etag' => '"r11f6443dd60a5f9d39b4101c1013c907"', 'name' => 'Wood shop'])]));
        $this->api->answer('GET', '/api/v1/areas', 200, A::list([
            PlaceScreensTest::area('wood', 'Wood shop', parent: 'main'),
            PlaceScreensTest::area('main', 'Main building'),
            ['retiredAt' => PlaceScreensTest::moment()] + PlaceScreensTest::area('old', 'Old shop'),
        ]));
    }
}
