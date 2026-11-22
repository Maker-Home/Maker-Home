<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Hardware\ListHardware;
use App\Http\Middleware\AnswerModal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\Reauthentications;
use App\Support\Kit\NoPermission;
use Carbon\CarbonImmutable;
use Dom\Element;
use Dom\HTMLDocument;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The Hardware page (docs/design.md D38, R586, R519, R576, INT-14, ACC-24), with the client faked: each piece
 * with its type, the types of credential it reads, its location, its status in plain words and when it was last seen, its version, its
 * screen and its demonstration; Set up offered only where the server takes it, and a sentence for a
 * piece that is set up; adding a piece and starting a set-up, each through the dialog that confirms it
 * is you, show the code once, Add hardware sending the types ticked only where they were changed; Reads, which sets what a piece reads;
 * revoking and retiring; the form of its screen; starting a demonstration
 * and ending one; the page marked to be read again; the entry of the Access group; and the Readers page
 * gone. A system admin and an area's steward each see what the server answers them. A viewer is drawn
 * every change disabled, and the page drawn with its view permission alone leaves out no control. Each
 * press and each modal of the page acts in place: its answer redraws the list, with its sentence as the
 * notice, and a refused press on a row is said as the notice, with the piece's name, since the list reads
 * itself again. Add hardware and Set up stay pages, since
 * each answer shows a set-up code once.
 */
final class HardwareScreensTest extends AdminScreenTestCase
{
    /** The version tag a form here is drawn with and sends back. */
    private const string TAG = '"r5d0e9f1a2b3c4d5e6f708192a3b4c5d6"';

    /** A QR picture as the API answers one, in the shape the server draws. */
    private const string IMAGE = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 29 29" role="img" aria-label="A set-up code to hold up to the reader"><rect width="29" height="29" fill="#fff"/><path d="M4 4h7v7h-7z" fill="#000"/></svg>';

    /** The moment the test runs at, which every moment of its answers is built from. */
    private CarbonImmutable $now;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::now('UTC')->startOfMinute();
        $this->travelTo($this->now);
    }

    public function test_a_system_admin_sees_every_piece_as_it_stands_and_is_offered_what_the_server_takes(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardware.manage', 'system.integrationKey.view']);
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list($this->pieces()));

        $page = $this->get('/admin/hardware');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Hardware');
        $this->assertSame(['limit' => '200'], $this->api->callsTo('GET', '/api/v1/hardware')[0]['query']);
        $page->assertSee('Everything attached or placed here: readers, tablets, stations and screens.');
        $page->assertSeeInOrder(['Name', 'Type', 'Reads', 'Location', 'Status', 'Version', 'Screen', 'Demonstration']);
        $page->assertDontSee('Says it is')->assertDontSee('Nothing yet')->assertDontSee('Its own words')->assertDontSee('Heartbeat')->assertDontSee('Where')
            ->assertDontSee('Overdue')->assertDontSee('Cut off')->assertDontSee('heard')->assertDontSee('Change what it shows');
        $page->assertSeeInOrder(['Front door', 'Reader', 'Badge, Class pass', 'None', 'Online', 'Last seen 8 seconds ago', 'makerhome-reader 1.4.0', 'welcome', 'None', 'Edit screen', 'Revoke']);
        $page->assertDontSee('Revoke it first')->assertDontSee('set it up again');
        $page->assertSeeInOrder(['Laser 1', 'Offline', 'Last seen 6 minutes ago', 'Unknown', 'In a demonstration', 'Laser cutter, until', 'It lets nobody in until the demonstration ends.']);
        $page->assertSeeInOrder(['Mill', 'Online', 'Never seen', 'Unknown']);
        $page->assertSeeInOrder(['New reader', 'Not set up', 'A set-up code works until', 'Set up']);
        $page->assertSeeInOrder(['Old door', 'Revoked', 'Last seen 2 hours ago', 'Unknown', 'Default', 'Set up']);
        $page->assertSeeInOrder(['Gone reader', 'Deleted']);
        $page->assertSee('<div id="hardwareList" data-mh-part data-mh-read-again="5">', false)->assertDontSee('readAgain.js', false);
        $page->assertSee('href="http://localhost/admin/hardware/new" data-mh-modal', false);
        $page->assertDontSee('not built yet');
        $this->assertSame(5, substr_count((string) $page->getContent(), 'data-testid="moveHardware"'), 'Move is offered for every piece that is not retired.');
        $this->assertSame(2, substr_count((string) $page->getContent(), 'data-testid="setUpHardware"'), 'Set up is offered for the piece not set up and the piece revoked alone.');
        $this->assertSame(3, substr_count((string) $page->getContent(), 'data-testid="revokeHardware"'), 'Revoke is offered for pieces online or offline alone.');
        $this->assertSame(5, substr_count((string) $page->getContent(), 'data-testid="retireHardware"'), 'A retired piece is offered nothing.');
        $this->assertSame(1, substr_count((string) $page->getContent(), 'class="badge me-1 bg-warning"'), 'The offline piece alone has the dot of offline.');
        $page->assertDontSee('/admin/readers', false);
    }

    public function test_an_area_steward_sees_what_the_server_answers_them_and_a_viewer_is_drawn_every_change_disabled(): void
    {
        $this->signInHolding(['access.hardware.view']);
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list([$this->piece('front', 'Front door')]));

        $page = $this->get('/admin/hardware');

        self::assertAdminPage($page);
        $page->assertSee('Front door')->assertDontSee('Laser 1');
        foreach (['addHardware', 'moveHardware', 'setCredentialTypes', 'revokeHardware', 'retireHardware', 'editScreen', 'startDemonstration'] as $testid) {
            PlaceScreensTest::assertDrawnDisabled($page, $testid);
        }
        $page->assertDontSee('href="http://localhost/admin/hardware/new"', false)->assertDontSee('data-testid="setUpHardware"', false);
    }

    public function test_the_hardware_page_drawn_with_the_view_permission_alone_leaves_out_no_control(): void
    {
        $this->assertControlsDisabledNotLeftOut('/admin/hardware', [PermissionKey::AccessHardwareView], function (): void {
            $this->api->answer('GET', '/api/v1/hardware', 200, A::list($this->pieces()));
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
        $this->signInHolding(['access.hardware.view', 'system.integrationKey.view']);

        $this->get('/admin/readers')->assertNotFound();
        $this->get('/admin/readers/'.A::id('front').'/demonstration')->assertNotFound();
        // A form sent to an address that names nothing is answered as one to any such address.
        $nothing = $this->put('/admin/nothingHere/'.A::id('front'))->getStatusCode();
        $this->put('/admin/readers/'.A::id('front').'/demonstration', ['choice' => 'frontDoor'])->assertStatus($nothing);
        $this->delete('/admin/readers/'.A::id('front').'/demonstration')->assertStatus($nothing);
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/hardware/'.A::id('front').'/demonstration'));
    }

    public function test_adding_a_reader_asks_for_the_reauthentication_and_shows_its_code_once(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardware.manage']);
        $this->choices();
        $form = $this->get('/admin/hardware/new');
        self::assertAdminPage($form);
        $form->assertSeeInOrder(['<label class="form-label" for="hardwareLocation">Location</label>', 'None', 'Main building', 'Wood shop', 'Laser cutter', 'Spare saw', 'The area it is in, or the tool it is on.'], false);
        $form->assertSee('Laser cutter (tool)</option>', false)->assertSee('Wood shop</option>', false)->assertDontSee('Wood shop (tool)', false);
        $form->assertDontSee('Where it is');
        $form->assertSee("\u{00A0}\u{00A0}\u{00A0}Wood shop", false)->assertSee("\u{00A0}\u{00A0}\u{00A0}\u{00A0}\u{00A0}\u{00A0}Laser cutter", false)->assertDontSee('Old shop');
        $form->assertSee('value="tool:'.A::id('laser').'"', false)->assertSee('value="area:'.A::id('wood').'"', false);
        $form->assertDontSee('name="areaId"', false)->assertDontSee('<optgroup', false);
        $form->assertSee('value="reader" checked', false)->assertSee('name="idempotencyKey"', false);
        $form->assertSee('action="http://localhost/admin/hardware" data-mh-shown-once data-testid="hardwareForm"', false);
        $form->assertSee('<legend class="form-label required">Type</legend>', false);
        $form->assertSeeInOrder(['<legend class="form-label">Reads</legend>', 'value="badge" checked', 'Badge', 'value="classPass" checked', 'Class pass', 'value="accessCard"', 'Access card'], false);
        $form->assertDontSee('value="accessCard" checked', false);
        preg_match('/name="idempotencyKey" value="([0-9a-f]{32})"/', (string) $form->getContent(), $key);
        $added = ['etag' => '"r62bce6f29e42f29945f9758bf438fa1d"', 'hardware' => $this->piece('new', 'Laser 2', 'notSetUp'), 'setUp' => ['code' => 'mhs_7KQ2XW9MPA4T', 'expiresAt' => $this->at('+10 minutes'), 'qrCode' => self::IMAGE]];

        $answer = $this->sendThroughReauthentication('POST', '/api/v1/hardware', 201, $added, '/admin/hardware/new', 'POST', '/admin/hardware', ['name' => 'Laser 2', 'type' => 'reader', 'credentialTypes' => ['badge', 'accessCard'], 'idempotencyKey' => $key[1] ?? ''], 'addHardware', []);

        $answer->assertStatus(201)->assertSee('mhs_7KQ2XW9MPA4T')->assertSee('Scan this code at the reader, or type it on its set-up page. It works once, for ten minutes');
        $answer->assertSee('Hold this picture up to the reader.')->assertSee('src="data:image/svg+xml;base64,'.base64_encode(self::IMAGE).'"', false)->assertSee('class="mh-set-up-qr"', false);
        $kept = (string) json_encode($this->app->make('session.store')->all());
        $this->assertStringContainsString('_token', $kept, 'The session read is the request\'s own.');
        $this->assertStringNotContainsString('mhs_7KQ2XW9MPA4T', $kept, 'The session holds neither the code nor its picture.');
        $this->assertStringNotContainsString(base64_encode(self::IMAGE), $kept);
        $sent = $this->api->callsTo('POST', '/api/v1/hardware')[1];
        $this->assertSame(['name' => 'Laser 2', 'type' => 'reader', 'credentialTypes' => ['badge', 'accessCard']], $sent['body'], 'The types ticked are sent, in the order of the list.');
        $this->assertSame($key[1] ?? null, $sent['headers']['Idempotency-Key'] ?? null);
    }

    public function test_add_hardware_left_with_its_starting_ticks_sends_no_types_so_the_server_starts_its_own(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardware.manage']);
        $added = ['etag' => '"r9a4da71be005e123b480131d6be13f77"', 'hardware' => $this->piece('new', 'Laser 3', 'notSetUp'), 'setUp' => ['code' => 'mhs_7KQ2XW9MPA4V', 'expiresAt' => $this->at('+10 minutes'), 'qrCode' => self::IMAGE]];
        $this->api->answer('POST', '/api/v1/hardware', 201, $added);

        $this->from('/admin/hardware/new')->post('/admin/hardware', ['name' => 'Laser 3', 'type' => 'reader', 'credentialTypes' => ['classPass', 'badge'], 'idempotencyKey' => str_repeat('a', 32)])->assertStatus(201);

        $this->assertSame(['name' => 'Laser 3', 'type' => 'reader'], $this->api->callsTo('POST', '/api/v1/hardware')[0]['body'], 'Ticks left as drawn are not sent, in any order.');
    }

    public function test_an_unknown_type_is_refused_before_the_api_is_asked(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardware.manage']);

        $this->choices();
        $this->assertBackWithRefusal($this->from('/admin/hardware/new')->post('/admin/hardware', ['name' => 'Lamp', 'type' => 'lamp']), '/admin/hardware/new', 'Choose what type of hardware it is.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/hardware'));
    }

    public function test_setting_up_shows_the_new_code_once_and_a_piece_set_up_is_told_to_be_revoked_first(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardware.manage']);
        $id = A::id('old');
        $this->api->answer('POST', '/api/v1/hardware/'.$id.'/setUps', 201, ['code' => 'mhs_ABCDEFGHJKMN', 'expiresAt' => $this->at('+10 minutes'), 'qrCode' => self::IMAGE]);

        $this->post('/admin/hardware/'.$id.'/setUps')->assertStatus(201)->assertSee('mhs_ABCDEFGHJKMN')->assertSee('It is shown this once and never again.')->assertSee('data-testid="setUpQr"', false);

        $setUp = A::id('front');
        $this->api->answer('POST', '/api/v1/hardware/'.$setUp.'/setUps', 422, A::refusal('alreadySetUp', 'This hardware is already set up. Revoke it first to set it up again.'));
        $this->from('/admin/hardware')->post('/admin/hardware/'.$setUp.'/setUps')->assertRedirect('/admin/hardware')->assertSessionHas(AdminFeedback::REFUSAL);
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list($this->pieces()));
        $this->get('/admin/hardware')->assertSee('This hardware is already set up. Revoke it first to set it up again.');
    }

    public function test_revoking_and_retiring_say_what_was_done(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardware.manage']);
        $id = A::id('front');
        $this->api->answer('DELETE', '/api/v1/hardware/'.$id.'/key', 200, $this->piece('front', 'Front door', 'revoked'));
        $this->api->answer('DELETE', '/api/v1/hardware/'.$id, 200, $this->piece('front', 'Front door', 'retired'));

        $this->from('/admin/hardware')->delete('/admin/hardware/'.$id.'/key', ['etag' => self::TAG])->assertRedirect('/admin/hardware')->assertSessionHas(AdminFeedback::DONE, 'Front door is revoked and works no more. Set it up again to bring it back.');
        $this->from('/admin/hardware')->delete('/admin/hardware/'.$id, ['etag' => self::TAG])->assertRedirect('/admin/hardware')->assertSessionHas(AdminFeedback::DONE, 'Front door was deleted. It works no more.');
    }

    public function test_the_screen_form_is_filled_in_and_sends_the_lines_in_their_order(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardware.manage']);
        $id = A::id('front');
        $this->api->answer('GET', '/api/v1/hardware/'.$id, 200, ['screen' => ['layout' => 'welcome', 'values' => ['heading' => 'Welcome']]] + $this->piece('front', 'Front door'));
        $form = $this->get('/admin/hardware/'.$id.'/screen');
        self::assertAdminPage($form);
        $form->assertSee('Edit screen')->assertSee('Save screen');
        $form->assertSee('value="welcome"', false)->assertSee('value="heading"', false)->assertSee('name="_method" value="PUT"', false);
        $form->assertSee('<input type="text" class="form-control" id="screenLayout" name="layout"', false)->assertSee('name="lineName7"', false)->assertDontSee('<select', false);
        $this->api->answer('PUT', '/api/v1/hardware/'.$id.'/screen', 200, ['screen' => ['layout' => 'welcome', 'values' => ['note' => 'Scan here', 'heading' => 'Hello']]] + $this->piece('front', 'Front door'));

        $this->put('/admin/hardware/'.$id.'/screen', ['layout' => 'welcome', 'lineName0' => 'note', 'lineText0' => 'Scan here', 'lineName1' => 'heading', 'lineText1' => 'Hello', 'lineName2' => '', 'lineText2' => '', 'etag' => self::TAG])
            ->assertRedirect('/admin/hardware')->assertSessionHas(AdminFeedback::DONE, 'Front door shows the screen welcome now.');

        $this->assertSame(['layout' => 'welcome', 'values' => ['note' => 'Scan here', 'heading' => 'Hello']], $this->api->callsTo('PUT', '/api/v1/hardware/'.$id.'/screen')[0]['body']);
    }

    public function test_the_screen_form_of_a_wall_display_is_one_select_of_none_and_each_layout_with_the_present_one_chosen(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardware.manage']);
        $id = A::id('wall');
        $this->api->answer('GET', '/api/v1/hardware/'.$id, 200, $this->wallDisplay('upcomingEvents'));

        $form = $this->get('/admin/hardware/'.$id.'/screen')->assertOk();

        $select = HTMLDocument::createFromString((string) $form->getContent(), LIBXML_NOERROR)->getElementById('screenLayout');
        $this->assertNotNull($select);
        $this->assertSame('SELECT', $select->tagName);
        $this->assertSame('Screen', trim((string) $select->ownerDocument?->querySelector('label[for="screenLayout"]')?->textContent));
        $options = array_map(static fn (Element $option): array => [$option->getAttribute('value'), trim((string) $option->textContent), $option->hasAttribute('selected')], iterator_to_array($select->querySelectorAll('option')));
        $this->assertSame([['', 'None', false], ['whosHere', "Who's here", false], ['upcomingEvents', 'Upcoming events', true]], $options);
        $form->assertDontSee('name="lineName0"', false)->assertDontSee('name="lineText0"', false);
    }

    public function test_saving_a_wall_displays_screen_sends_the_layout_chosen_and_no_values(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardware.manage']);
        $id = A::id('wall');
        $this->api->answer('PUT', '/api/v1/hardware/'.$id.'/screen', 200, $this->wallDisplay('whosHere'));

        $this->call('PUT', '/admin/hardware/'.$id.'/screen', ['layout' => 'whosHere', 'etag' => self::TAG], [], [], InPlace::fromModal('http://localhost/admin/hardware'))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost/admin/hardware');

        $this->assertSame(['layout' => 'whosHere', 'values' => []], $this->api->callsTo('PUT', '/api/v1/hardware/'.$id.'/screen')[0]['body']);
        $this->assertSame("Wall by the door shows the screen Who's here now.", session(AdminFeedback::DONE));
    }

    public function test_a_refused_wall_display_screen_is_drawn_by_the_field_in_the_servers_words(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardware.manage']);
        $id = A::id('wall');
        $this->api->answer('PUT', '/api/v1/hardware/'.$id.'/screen', 400, A::refusal('malformed', "Choose one of this type's screens.", ['layout' => "Choose one of this type's screens."]));

        $this->call('PUT', '/admin/hardware/'.$id.'/screen', ['layout' => 'welcome', 'etag' => self::TAG], [], [], InPlace::fromModal('http://localhost/admin/hardware'))
            ->assertRedirect('http://localhost/admin/hardware/'.$id.'/screen');
        $this->api->answer('GET', '/api/v1/hardware/'.$id, 200, $this->wallDisplay(''));
        $form = $this->get('/admin/hardware/'.$id.'/screen')->assertOk();

        $form->assertSee('data-mh-modal-refusal', false);
        $error = HTMLDocument::createFromString((string) $form->getContent(), LIBXML_NOERROR)->getElementById('screenLayoutError');
        $this->assertStringContainsString("Choose one of this type's screens.", (string) $error?->textContent);
        $form->assertSee('class="form-select is-invalid" id="screenLayout"', false);
    }

    public function test_the_screen_column_says_a_wall_displays_layout_in_words_and_none_for_an_empty_one(): void
    {
        $this->signInHolding(['access.hardware.view']);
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
        $this->signInHolding(['access.hardware.view', 'access.hardware.manage']);
        $id = A::id('front');
        $this->api->answer('GET', '/api/v1/hardware/'.$id, 200, $this->piece('front', 'Front door'));
        $this->get('/admin/hardware/'.$id.'/demonstration')->assertSeeInOrder(['Front door', 'Laser cutter', 'Another demonstration', 'Until']);
        $done = ['demonstration' => ['name' => 'laserFree', 'endsAt' => $this->at('+2 hours')]] + $this->piece('front', 'Front door');

        $answer = $this->sendThroughReauthentication('PUT', '/api/v1/hardware/'.$id.'/demonstration', 200, $done, '/admin/hardware/'.$id.'/demonstration', 'PUT', '/admin/hardware/'.$id.'/demonstration', ['choice' => 'laserFree', 'otherName' => '', 'endsAt' => '', 'etag' => self::TAG], 'setHardwareDemonstration', ['hardwareId' => $id]);

        $answer->assertRedirect('/admin/hardware')->assertSessionHas(AdminFeedback::DONE, 'Front door is showing the demonstration Laser cutter. It lets nobody in until the demonstration ends.');
        $this->assertSame(['name' => 'laserFree'], $this->api->callsTo('PUT', '/api/v1/hardware/'.$id.'/demonstration')[1]['body']);
        $this->api->answer('DELETE', '/api/v1/hardware/'.$id.'/demonstration', 200, $this->piece('front', 'Front door'));
        $this->from('/admin/hardware')->delete('/admin/hardware/'.$id.'/demonstration', ['etag' => self::TAG])->assertRedirect('/admin/hardware')->assertSessionHas(AdminFeedback::DONE, 'Front door is back in use. Its next scan is checked as usual.');
        $this->assertSame([], array_slice($this->api->callsTo('POST', '/api/v1/frontendReauthentications'), 1));
    }

    public function test_the_keys_page_sends_a_hardwares_key_to_the_hardware_page_and_offers_no_change(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.manage']);
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->answer('GET', '/api/v1/integrationKeys/'.A::id('front'), 200, ['type' => 'hardware'] + A::integrationKey('front', 'Front door', ['access.check.start']));

        $page = $this->get('/admin/keys/'.A::id('front'));

        $page->assertSee('data-testid="keyForHardware"', false)->assertSee('href="http://localhost/admin/hardware"', false);
        $page->assertDontSee('data-testid="changeKey"', false)->assertDontSee('data-testid="replaceKey"', false)->assertSee('data-testid="revokeKey"', false);
    }

    public function test_revoke_in_place_through_the_dialog_is_carried_out_once_and_a_refusal_after_it_is_said_as_the_notice(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardware.manage']);
        $this->api->answer('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());
        $this->api->answer('POST', '/api/v1/frontendReauthentications/'.A::id('reauthentication').'/answers', 204, null);

        $page = $this->revokeThroughTheDialog('front', 200, $this->piece('front', 'Front door', 'revoked'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">Front door is revoked and works no more. Set it up again to bring it back.</div>', $page);

        $page = $this->revokeThroughTheDialog('laser', 404, A::refusal('notFound', 'This hardware is in use. Try again when it is idle.'));
        $this->assertMatchesRegularExpression('#data-mh-notice\s*>.*?Laser 1: This hardware is in use\. Try again when it is idle\.#s', $page, 'A refusal after the dialog is said as the notice.');
        $this->assertStringNotContainsString('This hardware is in use.', InPlace::part($page, ListHardware::LIST));
    }

    public function test_revoke_in_place_redraws_the_list_with_the_piece_revoked_and_says_so(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardware.manage']);
        $id = A::id('front');
        $this->api->answer('DELETE', '/api/v1/hardware/'.$id.'/key', 200, $this->piece('front', 'Front door', 'revoked'));

        $list = $this->pressInPlace('DELETE', '/admin/hardware/'.$id.'/key', [$this->piece('front', 'Front door', 'revoked')], 'Front door is revoked and works no more. Set it up again to bring it back.');

        $this->assertStringContainsString('data-testid="setUpHardware"', $list, 'A piece revoked is offered Set up again.');
        $this->assertStringNotContainsString('data-testid="revokeHardware"', $list);
        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/hardware/'.$id.'/key'));
    }

    public function test_delete_in_place_redraws_the_list_without_the_pieces_controls_and_says_so(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardware.manage']);
        $id = A::id('front');
        $this->api->answer('DELETE', '/api/v1/hardware/'.$id, 200, $this->piece('front', 'Front door', 'retired'));

        $list = $this->pressInPlace('DELETE', '/admin/hardware/'.$id, [$this->piece('front', 'Front door', 'retired')], 'Front door was deleted. It works no more.');

        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/hardware/'.$id));

        $this->assertStringNotContainsString('data-testid="retireHardware"', $list, 'A piece deleted offers nothing more.');
    }

    public function test_ending_a_demonstration_in_place_redraws_the_list_with_no_demonstration_and_says_so(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardware.manage']);
        $id = A::id('laser');
        $this->api->answer('DELETE', '/api/v1/hardware/'.$id.'/demonstration', 200, $this->piece('laser', 'Laser 1'));

        $list = $this->pressInPlace('DELETE', '/admin/hardware/'.$id.'/demonstration', [$this->piece('laser', 'Laser 1')], 'Laser 1 is back in use. Its next scan is checked as usual.');

        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/hardware/'.$id.'/demonstration'));

        $this->assertStringNotContainsString('data-testid="hardwareInDemonstration"', $list);
        $this->assertStringNotContainsString('data-testid="endDemonstration"', $list);
    }

    public function test_a_refused_press_on_a_row_is_said_as_the_notice_with_the_pieces_name_and_not_drawn_in_the_list_that_reads_itself_again(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardware.manage']);
        $front = A::id('front');
        $laser = A::id('laser');
        $presses = [
            ['/api/v1/hardware/'.$front.'/key', '/admin/hardware/'.$front.'/key', 'Front door'],
            ['/api/v1/hardware/'.$front, '/admin/hardware/'.$front, 'Front door'],
            ['/api/v1/hardware/'.$laser.'/demonstration', '/admin/hardware/'.$laser.'/demonstration', 'Laser 1'],
        ];
        foreach ($presses as [$api, $path, $name]) {
            $this->api->answer('DELETE', $api, 404, A::refusal('notFound', 'This hardware is in use. Try again when it is idle.'));

            $this->call('DELETE', $path, ['etag' => self::TAG], [], [], InPlace::pressed(ListHardware::LIST, 'http://localhost/admin/hardware'))->assertRedirect('/admin/hardware');
            $this->api->answer('GET', '/api/v1/hardware', 200, A::list($this->pieces()));
            $page = (string) $this->get('/admin/hardware', InPlace::read(ListHardware::LIST))->assertOk()->getContent();

            $this->assertMatchesRegularExpression('#role="alert" data-testid="refusal" data-code="notFound" data-mh-notice\s*>.*?'.preg_quote($name.': This hardware is in use. Try again when it is idle.', '#').'#s', $page, 'It is said as the notice, naming the piece.');
            $this->assertStringNotContainsString('This hardware is in use.', InPlace::part($page, ListHardware::LIST), 'Nothing of it is drawn in the list, which reads itself again.');
            $this->assertSame(1, substr_count($page, 'This hardware is in use.'));
        }
    }

    public function test_each_modal_of_the_hardware_page_names_the_list_and_its_save_redraws_it_in_place(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardware.manage']);
        $id = A::id('front');
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list($this->pieces()));
        $page = (string) $this->get('/admin/hardware')->assertOk()->getContent();
        foreach (['moveHardware' => '/location', 'setCredentialTypes' => '/credentialTypes', 'editScreen' => '/screen', 'startDemonstration' => '/demonstration'] as $testid => $form) {
            $this->assertStringContainsString('href="http://localhost/admin/hardware/'.$id.$form.'" data-mh-modal="" data-mh-target="'.ListHardware::LIST.'" data-testid="'.$testid.'"', $page);
        }
        $this->assertMatchesRegularExpression('#<form class="mh-modal__form" method="post" action="http://localhost/admin/hardware/'.$id.'/key" data-mh-target="'.ListHardware::LIST.'"\s*>#', $page, 'Revoke keeps its "are you sure", and names the list.');
        $this->assertStringContainsString('data-mh-modal data-mh-page data-testid="addHardware"', $page, 'Add hardware shows its code once, on a page.');
        $this->assertStringContainsString('action="http://localhost/admin/hardware/'.A::id('new').'/setUps" class="d-inline" data-mh-shown-once="">', $page, 'Set up shows its code once, on a page, and names no part.');

        $this->api->answer('DELETE', '/api/v1/hardware/'.$id.'/location', 200, $this->piece('front', 'Front door'));
        $this->call('PUT', '/admin/hardware/'.$id.'/location', ['location' => '', 'etag' => self::TAG], [], [], InPlace::fromModal('http://localhost/admin/hardware'))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost/admin/hardware');
        $this->api->answer('PUT', '/api/v1/hardware/'.$id.'/screen', 200, ['screen' => ['layout' => 'welcome', 'values' => new \stdClass]] + $this->piece('front', 'Front door'));
        $this->call('PUT', '/admin/hardware/'.$id.'/screen', ['layout' => 'welcome', 'etag' => self::TAG], [], [], InPlace::fromModal('http://localhost/admin/hardware'))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost/admin/hardware');
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list([['screen' => ['layout' => 'welcome', 'values' => new \stdClass]] + $this->piece('front', 'Front door')]));

        $after = $this->get('/admin/hardware', InPlace::read(ListHardware::LIST))->assertOk();

        $this->assertStringContainsString('data-testid="hardwareScreen" data-label="Screen">welcome</td>', InPlace::part((string) $after->getContent(), ListHardware::LIST));
        $after->assertSee('data-mh-notice data-testid="done">Front door shows the screen welcome now.</div>', false);
    }

    public function test_the_reads_column_says_each_type_the_server_answers_in_words_in_its_order(): void
    {
        $this->signInHolding(['access.hardware.view']);
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list([['credentialTypes' => ['badge', 'classPass', 'accessCard']] + $this->piece('front', 'Front door'), ['credentialTypes' => ['accessCard']] + $this->piece('mill', 'Mill')]));

        $list = InPlace::part((string) $this->get('/admin/hardware')->assertOk()->getContent(), ListHardware::LIST);

        $this->assertStringContainsString('data-testid="hardwareReads" data-label="Reads">Badge, Class pass, Access card</td>', $list);
        $this->assertStringContainsString('data-testid="hardwareReads" data-label="Reads">Access card</td>', $list);
    }

    public function test_reads_ticks_what_the_piece_reads_sends_the_list_ticked_and_redraws_the_list_in_place(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardware.manage']);
        $id = A::id('front');
        $this->api->answer('GET', '/api/v1/hardware/'.$id, 200, $this->piece('front', 'Front door'));
        $form = $this->get('/admin/hardware/'.$id.'/credentialTypes')->assertOk();
        $form->assertSee('What Front door reads')->assertSee('action="http://localhost/admin/hardware/'.$id.'/credentialTypes"', false)->assertSee('name="_method" value="PUT"', false);
        $form->assertSeeInOrder(['value="badge" checked', 'value="classPass" checked'], false);
        $form->assertSee('value="accessCard"', false)->assertDontSee('value="accessCard" checked', false)->assertDontSee('name="idempotencyKey"', false);
        $read = ['credentialTypes' => ['badge', 'accessCard']] + $this->piece('front', 'Front door');
        $this->api->answer('PUT', '/api/v1/hardware/'.$id.'/credentialTypes', 200, $read);

        $this->call('PUT', '/admin/hardware/'.$id.'/credentialTypes', ['credentialTypes' => ['accessCard', 'badge'], 'etag' => self::TAG], [], [], InPlace::fromModal('http://localhost/admin/hardware'))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost/admin/hardware');
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list([$read]));
        $after = $this->get('/admin/hardware', InPlace::read(ListHardware::LIST))->assertOk();

        $this->assertSame([['credentialTypes' => ['badge', 'accessCard']]], array_column($this->api->callsTo('PUT', '/api/v1/hardware/'.$id.'/credentialTypes'), 'body'), 'The ticks are sent whole, in the order of the list.');
        $this->assertStringContainsString('data-label="Reads">Badge, Access card</td>', InPlace::part((string) $after->getContent(), ListHardware::LIST));
        $after->assertSee('data-mh-notice data-testid="done">Front door reads Badge, Access card now.</div>', false);
    }

    public function test_a_refused_reads_is_drawn_in_its_form_in_the_servers_words_with_what_was_ticked(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardware.manage']);
        $id = A::id('front');
        $this->api->answer('PUT', '/api/v1/hardware/'.$id.'/credentialTypes', 400, A::refusal('malformed', 'Choose at least one type.', ['credentialTypes' => 'Choose at least one type.']));

        $this->call('PUT', '/admin/hardware/'.$id.'/credentialTypes', ['credentialTypes' => ['classPass'], 'etag' => self::TAG], [], [], InPlace::fromModal('http://localhost/admin/hardware'))
            ->assertRedirect('http://localhost/admin/hardware/'.$id.'/credentialTypes');
        $this->api->answer('GET', '/api/v1/hardware/'.$id, 200, $this->piece('front', 'Front door'));
        $form = $this->get('/admin/hardware/'.$id.'/credentialTypes')->assertOk();

        $form->assertSee('data-mh-modal-refusal', false)->assertSee('Choose at least one type.');
        $form->assertSee('value="classPass" checked', false)->assertDontSee('value="badge" checked', false);
    }

    public function test_reads_sends_the_tag_it_was_drawn_with_and_a_change_since_is_drawn_in_place_from_the_piece_as_it_stands(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardware.manage']);
        $id = A::id('front');
        $drawn = $this->piece('front', 'Front door')['etag'];
        $this->api->answer('GET', '/api/v1/hardware/'.$id, 200, $this->piece('front', 'Front door'));
        $this->api->answer('PUT', '/api/v1/hardware/'.$id.'/credentialTypes', 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->answer('GET', '/api/v1/hardware/'.$id, 200, ['etag' => '"r0000000000000000000000000000beef"', 'name' => 'Main door'] + $this->piece('front', 'Front door'));

        $this->get('/admin/hardware/'.$id.'/credentialTypes')->assertOk()->assertSee('<input type="hidden" name="etag" value="'.e($drawn).'">', false);
        $this->call('PUT', '/admin/hardware/'.$id.'/credentialTypes', ['credentialTypes' => ['classPass'], 'etag' => $drawn], [], [], InPlace::fromModal('http://localhost/admin/hardware'))
            ->assertRedirect('http://localhost/admin/hardware/'.$id.'/credentialTypes');

        $this->assertSame($drawn, $this->api->callsTo('PUT', '/api/v1/hardware/'.$id.'/credentialTypes')[0]['headers']['If-Match'] ?? null);
        $form = $this->get('/admin/hardware/'.$id.'/credentialTypes')->assertOk();
        $form->assertSeeInOrder(['What Main door reads', 'data-mh-modal-refusal', 'Someone changed this since you opened it. Open it again and make your change there.'], false);
        $form->assertSee('value="classPass" checked', false)->assertSee('<input type="hidden" name="etag" value="'.e($drawn).'">', false);
    }

    public function test_a_viewer_is_drawn_each_change_disabled_inside_the_list(): void
    {
        $this->signInHolding(['access.hardware.view']);
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list($this->pieces()));

        $list = InPlace::part((string) $this->get('/admin/hardware', InPlace::read(ListHardware::LIST))->assertOk()->getContent(), ListHardware::LIST);

        $part = HTMLDocument::createFromString($list, LIBXML_NOERROR);
        foreach (['moveHardware', 'setCredentialTypes', 'editScreen', 'revokeHardware', 'retireHardware'] as $testid) {
            $control = $part->querySelector('[data-testid="'.$testid.'"]');
            $this->assertNotNull($control, $testid.' is drawn in the list.');
            $this->assertSame('BUTTON', $control->tagName);
            $this->assertTrue($control->hasAttribute('disabled'), $testid.' is disabled.');
            $this->assertSame(NoPermission::WORDS, $control->getAttribute('title'));
        }
    }

    /**
     * Revoke a piece in place where the server first asks the person to confirm it is them: the press
     * sent as the script sends it, the page the script then goes to, which draws the dialog, and the
     * dialog answered. Holds that the press was sent once before the dialog and once after it, as made,
     * and never again.
     *
     * @param  string  $word  The word the piece's id is made from.
     * @param  int  $status  The status the press is answered with after the dialog.
     * @param  array<string, mixed>  $answer  That answer's body.
     * @return string The Hardware page drawn after the dialog's answer.
     */
    private function revokeThroughTheDialog(string $word, int $status, array $answer): string
    {
        $id = A::id($word);
        $api = '/api/v1/hardware/'.$id.'/key';
        $this->api->answer('DELETE', $api, 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->answer('DELETE', $api, $status, $answer);

        $this->call('DELETE', '/admin/hardware/'.$id.'/key', ['etag' => self::TAG], [], [], InPlace::pressed(ListHardware::LIST, 'http://localhost/admin/hardware'))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, '/admin/hardware');
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list($this->pieces()));
        $this->get('/admin/hardware', InPlace::read(ListHardware::LIST))->assertOk()->assertSee('data-mh-confirm', false);
        $dialog = session(Reauthentications::DIALOG_KEY);
        $this->assertIsArray($dialog, 'The page the script goes to draws the dialog, kept for that load.');
        $state = $dialog['state'];
        $this->assertIsString($state);

        $this->from('http://localhost/admin/hardware')->call('DELETE', '/admin/hardware/'.$id.'/key', [Reauthentications::STATE_FIELD => $state, Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456'])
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
     * The pieces the list answers: two online, one of them never seen; one offline in a demonstration;
     * one not set up with a code waiting; one revoked; one retired.
     *
     * @return list<array<string, mixed>>
     */
    private function pieces(): array
    {
        return [
            ['lastSeenAt' => $this->at('-8 seconds'), 'software' => ['name' => 'makerhome-reader', 'version' => '1.4.0'], 'screen' => ['layout' => 'welcome', 'values' => new \stdClass]] + $this->piece('front', 'Front door'),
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
            'lastSeenAt' => null, 'software' => null,
            'screen' => ['layout' => '', 'values' => new \stdClass], 'demonstration' => null, 'pointedAt' => null, 'session' => null, 'key' => null, 'addedBy' => null,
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
