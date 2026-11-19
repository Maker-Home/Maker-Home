<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Services\Admin\AdminFeedback;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The Hardware page (docs/design.md D38, R586, R519, R576, INT-14), with the client faked: each piece
 * with its type, its location, its status in plain words and when it was last seen, its version, its
 * screen and its demonstration; Set up offered only where the server takes it, and a sentence for a
 * piece that is set up; adding a piece and starting a set-up, each through the dialog that confirms it
 * is you, show the code once; revoking and retiring; the form of its screen; starting a demonstration
 * and ending one; the page marked to be read again; the entry of the Access group; and the Readers page
 * gone. A system admin and an area's steward each see what the server answers them. A viewer is drawn
 * every change disabled, and the page drawn with its view permission alone leaves out no control.
 */
final class HardwareScreensTest extends AdminScreenTestCase
{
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
        $page->assertSeeInOrder(['Name', 'Type', 'Location', 'Status', 'Version', 'Screen', 'Demonstration']);
        $page->assertDontSee('Says it is')->assertDontSee('Nothing yet')->assertDontSee('Its own words')->assertDontSee('Heartbeat')->assertDontSee('Where')
            ->assertDontSee('Overdue')->assertDontSee('Cut off')->assertDontSee('heard')->assertDontSee('Change what it shows');
        $page->assertSeeInOrder(['Front door', 'Reader', 'None', 'Online', 'Last seen 8 seconds ago', 'makerhome-reader 1.4.0', 'welcome', 'None', 'Edit screen', 'Revoke']);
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
        foreach (['addHardware', 'moveHardware', 'revokeHardware', 'retireHardware', 'editScreen', 'startDemonstration'] as $testid) {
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
        preg_match('/name="idempotencyKey" value="([0-9a-f]{32})"/', (string) $form->getContent(), $key);
        $added = ['hardware' => $this->piece('new', 'Laser 2', 'notSetUp'), 'setUp' => ['code' => 'mhs_7KQ2XW9MPA4T', 'expiresAt' => $this->at('+10 minutes'), 'qrCode' => self::IMAGE]];

        $answer = $this->sendThroughReauthentication('POST', '/api/v1/hardware', 201, $added, '/admin/hardware/new', 'POST', '/admin/hardware', ['name' => 'Laser 2', 'type' => 'reader', 'idempotencyKey' => $key[1] ?? ''], 'addHardware', []);

        $answer->assertStatus(201)->assertSee('mhs_7KQ2XW9MPA4T')->assertSee('Scan this code at the reader, or type it on its set-up page. It works once, for ten minutes');
        $answer->assertSee('Hold this picture up to the reader.')->assertSee('src="data:image/svg+xml;base64,'.base64_encode(self::IMAGE).'"', false)->assertSee('class="mh-set-up-qr"', false);
        $kept = (string) json_encode($this->app->make('session.store')->all());
        $this->assertStringContainsString('_token', $kept, 'The session read is the request\'s own.');
        $this->assertStringNotContainsString('mhs_7KQ2XW9MPA4T', $kept, 'The session holds neither the code nor its picture.');
        $this->assertStringNotContainsString(base64_encode(self::IMAGE), $kept);
        $sent = $this->api->callsTo('POST', '/api/v1/hardware')[1];
        $this->assertSame(['name' => 'Laser 2', 'type' => 'reader'], $sent['body']);
        $this->assertSame($key[1] ?? null, $sent['headers']['Idempotency-Key'] ?? null);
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

        $this->from('/admin/hardware')->delete('/admin/hardware/'.$id.'/key')->assertRedirect('/admin/hardware')->assertSessionHas(AdminFeedback::DONE, 'Front door is revoked and works no more. Set it up again to bring it back.');
        $this->from('/admin/hardware')->delete('/admin/hardware/'.$id)->assertRedirect('/admin/hardware')->assertSessionHas(AdminFeedback::DONE, 'Front door was deleted. It works no more.');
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
        $this->api->answer('PUT', '/api/v1/hardware/'.$id.'/screen', 200, ['screen' => ['layout' => 'welcome', 'values' => ['note' => 'Scan here', 'heading' => 'Hello']]] + $this->piece('front', 'Front door'));

        $this->put('/admin/hardware/'.$id.'/screen', ['layout' => 'welcome', 'lineName0' => 'note', 'lineText0' => 'Scan here', 'lineName1' => 'heading', 'lineText1' => 'Hello', 'lineName2' => '', 'lineText2' => ''])
            ->assertRedirect('/admin/hardware')->assertSessionHas(AdminFeedback::DONE, 'Front door shows the screen welcome now.');

        $this->assertSame(['layout' => 'welcome', 'values' => ['note' => 'Scan here', 'heading' => 'Hello']], $this->api->callsTo('PUT', '/api/v1/hardware/'.$id.'/screen')[0]['body']);
    }

    public function test_starting_a_demonstration_asks_for_the_reauthentication_and_ending_one_asks_none(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardware.manage']);
        $id = A::id('front');
        $this->api->answer('GET', '/api/v1/hardware/'.$id, 200, $this->piece('front', 'Front door'));
        $this->get('/admin/hardware/'.$id.'/demonstration')->assertSeeInOrder(['Front door', 'Laser cutter', 'Another demonstration', 'Until']);
        $done = ['demonstration' => ['name' => 'laserFree', 'endsAt' => $this->at('+2 hours')]] + $this->piece('front', 'Front door');

        $answer = $this->sendThroughReauthentication('PUT', '/api/v1/hardware/'.$id.'/demonstration', 200, $done, '/admin/hardware/'.$id.'/demonstration', 'PUT', '/admin/hardware/'.$id.'/demonstration', ['choice' => 'laserFree', 'otherName' => '', 'endsAt' => ''], 'setHardwareDemonstration', ['hardwareId' => $id]);

        $answer->assertRedirect('/admin/hardware')->assertSessionHas(AdminFeedback::DONE, 'Front door is showing the demonstration Laser cutter. It lets nobody in until the demonstration ends.');
        $this->assertSame(['name' => 'laserFree'], $this->api->callsTo('PUT', '/api/v1/hardware/'.$id.'/demonstration')[1]['body']);
        $this->api->answer('DELETE', '/api/v1/hardware/'.$id.'/demonstration', 200, $this->piece('front', 'Front door'));
        $this->from('/admin/hardware')->delete('/admin/hardware/'.$id.'/demonstration')->assertRedirect('/admin/hardware')->assertSessionHas(AdminFeedback::DONE, 'Front door is back in use. Its next scan is checked as usual.');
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
            ['setUpExpiresAt' => $this->at('+9 minutes')] + $this->piece('new', 'New reader', 'notSetUp'),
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
            'id' => A::id($word), 'name' => $name, 'createdAt' => $this->at('-1 day'), 'type' => 'reader', 'location' => null, 'area' => null, 'inService' => true, 'outOfServiceReason' => null, 'state' => $state, 'setUpExpiresAt' => null,
            'lastSeenAt' => null, 'software' => null,
            'screen' => ['layout' => '', 'values' => new \stdClass], 'demonstration' => null, 'key' => null, 'addedBy' => null,
        ];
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
        $this->api->answer('GET', '/api/v1/tools', 200, A::list([PlaceScreensTest::tool('spare', 'Spare saw'), PlaceScreensTest::tool('laser', 'Laser cutter', ['id' => A::id('wood'), 'name' => 'Wood shop'])]));
        $this->api->answer('GET', '/api/v1/areas', 200, A::list([
            PlaceScreensTest::area('wood', 'Wood shop', parent: 'main'),
            PlaceScreensTest::area('main', 'Main building'),
            ['retiredAt' => PlaceScreensTest::moment()] + PlaceScreensTest::area('old', 'Old shop'),
        ]));
    }
}
