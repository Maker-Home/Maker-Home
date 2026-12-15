<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Certifications\ShowCertification;
use App\Http\Controllers\Admin\Certifications\ShowGrantCertification;
use App\Http\Middleware\RespondToModal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\Reauthentications;
use App\Support\Kit\NoPermission;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The admin's screens of certifications (docs/design.md CERT-1, CERT-2, CERT-4, CERT-6, CERT-9), with the
 * client faked: the Certifications page and its menu entry in the Access group; a certification's page
 * with its Facts, Required by and its Holders, each with its note and the reason it was revoked, and Grant
 * and Revoke drawn disabled for a caller who may not; a new certification's page and a certification's page,
 * each sending what the operation takes (the rest of the page as its form is CertificationPageTest's); Delete, and its refusal in the API's words; Grant from the
 * certification's page, which searches the roll, and the form on the person's that grants with a note
 * through the reauthentication, and a grant refused for missing requirements (CERT-15) drawn again with a
 * warning naming each with what asks it and Grant anyway, which sends the override with what was typed only
 * where this session drew the warning for that person and certification, once, through the reauthentication
 * too, is offered again with its key after an unsure answer, and is drawn disabled where the server refused
 * it to the caller; a holder's row saying what a grant was made
 * without; Revoke with the reason; the Requires card on a tool's and an area's page,
 * with Add through the reauthentication and Remove, an area saying of each whether it is required. Each
 * page drawn with its view permission alone leaves out no control. The Certifications card on a person's
 * page is PersonPageTest's. Each press and each modal acts in place: a revoke redraws the certification's holders, a grant or a revoke on a person's page that page's
 * Certifications card, and Add and Remove the place's Requires card; a refused Delete or Remove is drawn
 * in its part, beside the press.
 */
final class CertificationScreensTest extends AdminScreenTestCase
{
    /** The version tag a form here is drawn with and sends back. */
    private const string TAG = '"r5d0e9f1a2b3c4d5e6f708192a3b4c5d6"';

    public function test_the_certifications_page_lists_each_one_grouped_by_area_and_offers_new_to_a_manager_in_the_access_group(): void
    {
        // More than a flat menu's entries, so that the menu is drawn in its groups.
        $this->signInHolding(['certifications.certification.view', 'certifications.certification.create', 'certifications.certification.delete', 'certifications.certification.edit', 'certifications.certificationDocument.create', 'access.accessRecord.view', 'access.toolSession.view', 'access.tool.view', 'access.area.view', 'access.hardware.view', 'access.hardwareRelease.view',
            'members.person.identify', 'members.personList.view', 'system.role.view', 'system.setting.view', 'system.job.view', 'system.scheduledJob.view', 'system.logEntry.view']);
        $this->api->respond('GET', '/api/v1/certifications', 200, A::list([
            self::certification('laser', 'Laser engraver', ['area' => ['id' => A::id('wood'), 'etag' => '"ra968cefe7db981439808acf4d1e17b65"', 'name' => 'Wood shop'], 'validityDays' => 365]),
            self::certification('orient', 'Orientation'),
            ['retiredAt' => self::moment()] + self::certification('old', 'Old lathe'),
        ]));
        $this->api->respond('GET', '/api/v1/areas', 200, A::list([PlaceScreensTest::area('main', 'Main building'), PlaceScreensTest::area('wood', 'Wood shop', parent: 'main')]));

        $page = $this->get('/admin/certifications');

        self::assertAdminPage($page);
        self::assertMenuEntryIn($page, 'Certifications', 'Access');
        $page->assertSeeInOrder(['Name', 'Valid for', 'Status']);
        $page->assertSeeInOrder(['data-testid="certificationGroup"', 'The whole organization', 'Orientation', 'Does not expire', 'Active', 'Old lathe', 'Deleted',
            'data-testid="certificationGroup"', 'Wood shop', 'Laser engraver', '365 days', 'Active'], false);
        $this->assertSame(2, substr_count((string) $page->getContent(), 'data-testid="certificationGroup"'), 'One heading for each area.');
        $page->assertSee('href="http://localhost/admin/certifications/'.A::id('laser').'?from=%2Fadmin%2Fcertifications"', false);
        $page->assertSee('href="http://localhost/admin/certifications/new" data-testid="addCertification"', false);
    }

    public function test_a_viewer_is_drawn_new_certification_disabled(): void
    {
        $this->signInHolding(['certifications.certification.view']);
        $this->api->respond('GET', '/api/v1/certifications', 200, A::list([]));

        $page = $this->get('/admin/certifications');

        self::assertAdminPage($page);
        $page->assertSee('No certifications yet.')->assertDontSee('href="http://localhost/admin/certifications/new"', false);
        PlaceScreensTest::assertDrawnDisabled($page, 'addCertification');
        self::assertMenuOffers($page, 'Certifications');
    }

    public function test_a_person_who_may_not_see_certifications_has_no_menu_entry(): void
    {
        $this->signInHolding(['access.tool.view']);
        $this->api->respond('GET', '/api/v1/tools', 200, A::list([]));

        self::assertMenuDisables($this->get('/admin/tools'), 'Certifications');
    }

    public function test_a_certifications_page_shows_its_facts_and_its_holders_with_grant_and_revoke(): void
    {
        $this->signInHolding(['certifications.certification.view', 'certifications.certification.create', 'certifications.certification.delete', 'certifications.certification.edit', 'certifications.certificationDocument.create', 'certifications.certificationHolding.view', 'certifications.certificationHolding.create', 'certifications.certificationHolding.revoke']);
        $id = A::id('laser');
        $this->api->respond('GET', '/api/v1/certifications/'.$id, 200, self::certification('laser', 'Laser engraver', [
            'validityDays' => 365, 'renewalMethods' => ['refresherProgram', 'grant'], 'description' => "Safe use of the laser.\nAir assist on.",
            'program' => ['id' => A::id('basics'), 'etag' => '"r9655c4ed73af4eb60d53ba3688e9493b"', 'name' => 'Laser basics'], 'refresherProgram' => ['id' => A::id('refresh'), 'etag' => '"r3ee4f7d5d3132b196b8b35fa56fdd711"', 'name' => 'Laser refresher'],
            'requiredBy' => ['tools' => [['id' => A::id('laserTool'), 'etag' => '"r158e8521bbae17df59acc2e6f9990172"', 'name' => 'Laser engraver one']], 'areas' => [['id' => A::id('wood'), 'etag' => '"ra968cefe7db981439808acf4d1e17b65"', 'name' => 'Wood shop']], 'programs' => []],
        ]));
        $this->api->respond('GET', '/api/v1/certificationHoldings', 200, A::list([
            self::holding('ada', 'ada', 'Ada Member', 'laser', 'Laser engraver', 'current', ['note' => 'Cut a test piece <b>safely</b>.']),
            self::holding('bo', 'bo', 'Bo Member', 'laser', 'Laser engraver', 'revoked', revocation: ['revokedAt' => self::moment(), 'revokedBy' => null, 'reason' => 'Left it running.']),
        ]));

        $page = $this->get('/admin/certifications/'.$id);

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Laser engraver', 'Details', 'Name', 'value="Laser engraver"', 'Description', 'Safe use of the laser.', 'Air assist on.', 'Area', 'The whole organization', 'Valid for, in days', 'value="365"',
            'Renews by', 'value="refresherProgram" checked', 'Refreshed by Laser refresher', 'value="program"', 'Granted by Laser basics', 'value="grant" checked', 'Status', 'Active'], false);
        $page->assertSeeInOrder(['Required by', 'Laser engraver one', 'Wood shop']);
        $page->assertSee('href="http://localhost/admin/tools/'.A::id('laserTool').'"', false);
        $page->assertSee('href="http://localhost/admin/areas/'.A::id('wood').'"', false);
        $page->assertSeeInOrder(['Holders', 'Grant', 'Name', 'Status', 'Valid until', 'Last granted', 'Note', 'Ada Member', 'Current', 'Granted by hand', 'Cut a test piece &lt;b&gt;safely&lt;/b&gt;.', 'Bo Member', 'Revoked', 'Reason: Left it running.'], false);
        $this->assertSame(['certificationId' => $id, 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/certificationHoldings')[0]['query']);
        $page->assertSee('href="http://localhost/admin/certifications/'.$id.'/holders/new" data-mh-modal data-mh-target="'.ShowCertification::HOLDERS.'" data-testid="grantCertification"', false);
        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-testid="revokeHolding"'), 'A holding revoked already is offered no Revoke.');
        $page->assertSee('href="http://localhost/admin/certificationHoldings/'.A::id('ada').'/revoke?from=certification"', false);
        $page->assertDontSee('data-testid="editCertification"', false)->assertSee('data-testid="deleteCertification"', false);
    }

    public function test_a_certifications_page_names_its_program_s_synced_channels_with_their_service_and_says_people_are_removed_from_it_where_they_are(): void
    {
        $this->signInHolding(['certifications.certification.view', 'messages.directorySync.view']);
        $id = A::id('laser');
        $this->api->respond('GET', '/api/v1/certifications/'.$id, 200, self::certification('laser', 'Laser engraver', [
            'program' => ['id' => A::id('basics'), 'etag' => '"r9655c4ed73af4eb60d53ba3688e9493b"', 'name' => 'Laser basics'], 'removesFromProgramChannel' => true,
        ]));
        $this->api->respond('GET', '/api/v1/directorySyncs', 200, A::list([[
            'id' => A::id('basicsChannel'), 'etag' => '"rffbeb1a2f010a2c7e38f588ae201048d"', 'plugin' => ['id' => A::id('chatPlugin'), 'etag' => '"r7069dee660d72d35a9e8e0591adb12db"', 'name' => 'Chat'], 'channelId' => 'C0BASICS', 'channelName' => 'laser-basics', 'channelPrivate' => false,
            'peopleSet' => ['set' => 'completedProgram', 'record' => ['id' => A::id('basics'), 'etag' => '"r9655c4ed73af4eb60d53ba3688e9493b"', 'name' => 'Laser basics']],
            'removesPeople' => true, 'syncedAt' => null, 'problem' => null, 'createdAt' => A::MOMENT,
        ], [
            'id' => A::id('basicsCrew'), 'etag' => '"rffbeb1a2f010a2c7e38f588ae201048e"', 'plugin' => ['id' => A::id('otherChat'), 'etag' => '"ra721b118d948eff3d54ec2c243b37f1f"', 'name' => 'Other chat'], 'channelId' => 'C0CREW', 'channelName' => 'laser-crew', 'channelPrivate' => true,
            'peopleSet' => ['set' => 'completedProgram', 'record' => ['id' => A::id('basics'), 'etag' => '"r9655c4ed73af4eb60d53ba3688e9493b"', 'name' => 'Laser basics']],
            'removesPeople' => true, 'syncedAt' => null, 'problem' => null, 'createdAt' => A::MOMENT,
        ]]));

        $page = $this->get('/admin/certifications/'.$id);

        $page->assertSeeInOrder(['Granted by', 'Laser basics', 'Program directory synced to', 'Chat: laser-basics, Other chat: laser-crew', 'People are removed from the channel when this certification expires or is revoked.']);
        $this->assertSame(['set' => 'completedProgram', 'recordId' => A::id('basics'), 'limit' => '10'], $this->api->callsTo('GET', '/api/v1/directorySyncs')[0]['query']);
    }

    public function test_a_certifications_page_shows_the_programs_that_grant_and_refresh_it_read_only_each_a_link_to_the_program(): void
    {
        $this->signInHolding(['certifications.certification.view', 'certifications.certification.create', 'certifications.certification.delete', 'certifications.certification.edit', 'certifications.certificationDocument.create']);
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([]));
        $id = A::id('laser');
        $this->api->respond('GET', '/api/v1/certifications/'.$id, 200, self::certification('laser', 'Laser engraver', [
            'program' => ['id' => A::id('basics'), 'etag' => '"r9655c4ed73af4eb60d53ba3688e9493b"', 'name' => 'Laser basics'],
        ]));

        $html = (string) $this->get('/admin/certifications/'.$id)->assertOk()->getContent();

        $granted = (string) preg_replace('/.*data-testid="certificationGrantedBy"(.*?)data-testid="certificationRefreshedBy".*/s', '$1', $html);
        $this->assertStringContainsString('<a href="http://localhost/admin/programs/'.A::id('basics').'">Laser basics</a>', $granted);
        $this->assertStringContainsString('Set on the program\'s page.', $granted);
        $this->assertMatchesRegularExpression('#data-testid="certificationRefreshedBy"[^>]*>\s*<div class="form-label">Refreshed by</div>\s*<p[^>]*>\s*None\s*</p>#', $html, 'No program refreshes it.');
        $this->assertStringNotContainsString('name="programId"', $html);
        $this->assertStringNotContainsString('name="refresherProgramId"', $html);
        $this->assertStringContainsString('No program refreshes it yet. Set that on the program&#039;s page.', $html);
    }

    public function test_a_viewer_of_certifications_alone_is_shown_no_holders_and_drawn_edit_and_delete_disabled(): void
    {
        $this->signInHolding(['certifications.certification.view']);
        $id = A::id('laser');
        $this->api->respond('GET', '/api/v1/certifications/'.$id, 200, self::certification('laser', 'Laser engraver'));

        $page = $this->get('/admin/certifications/'.$id);

        self::assertAdminPage($page);
        $page->assertSee('Laser engraver')->assertDontSee('data-testid="certificationHolders"', false);
        $page->assertDontSee('certificationRequiresIdCheck', false);
        PlaceScreensTest::assertDrawnDisabled($page, 'deleteCertification');
        $page->assertDontSee('/edit"', false)->assertDontSee(' id="deleteCertification"', false);
        foreach (['grantCertification', 'revokeHolding'] as $testid) {
            $page->assertDontSee('data-testid="'.$testid.'"', false);
        }
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/certificationHoldings'));
    }

    public function test_a_refused_holders_list_is_shown_in_the_apis_words(): void
    {
        $this->signInHolding(['certifications.certification.view', 'certifications.certificationHolding.view', 'certifications.certificationHolding.create']);
        $id = A::id('orient');
        $this->api->respond('GET', '/api/v1/certifications/'.$id, 200, self::certification('orient', 'Orientation'));
        $this->api->respond('GET', '/api/v1/certificationHoldings', 503, A::refusal('unavailable', 'The holders cannot be read now.'));

        $page = $this->get('/admin/certifications/'.$id);

        $page->assertOk()->assertSee('The holders cannot be read now.');
    }

    public function test_defining_a_certification_sends_what_the_form_holds_with_its_key(): void
    {
        $this->signInHolding(['certifications.certification.view', 'certifications.certification.create', 'certifications.certification.delete', 'certifications.certification.edit', 'certifications.certificationDocument.create', 'access.area.view']);
        $this->api->respond('GET', '/api/v1/areas', 200, A::list([PlaceScreensTest::area('main', 'Main building'), PlaceScreensTest::area('wood', 'Wood shop', parent: 'main')]));
        foreach (['main' => 'Main building', 'wood' => 'Wood shop'] as $word => $name) {
            $this->api->respond('GET', '/api/v1/areas/'.A::id($word), 200, ['hardware' => [], 'requirements' => [], 'certifications' => []] + PlaceScreensTest::area($word, $name, parent: $word === 'wood' ? 'main' : null));
        }
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([]));

        $form = $this->get('/admin/certifications/new');

        self::assertAdminPage($form);
        $form->assertSeeInOrder(['New certification', 'Name', 'Description', 'Area', 'The whole organization', 'Main building', 'Wood shop', 'The area it belongs to. That area&#039;s steward can grant and revoke it.',
            'Valid for, in days', 'Renews by', 'Refresher program', 'No program is linked yet.', 'The program again', 'No program is linked yet.', 'New grant by hand',
            'Renewal opens, days before it expires', 'Can be renewed, days after it expires', 'Granted by', 'None', 'Refreshed by', 'None', 'Remove people from the program&#039;s channel when this certification expires or is revoked',
            'Turning this on removes from the program&#039;s channel, at the next sync, everyone whose certification has expired or been revoked. Each is told.'], false);
        $form->assertSee('>Create</button>', false);
        $form->assertSee('name="idempotencyKey"', false)->assertDontSee('name="programId"', false)->assertDontSee('name="refresherProgramId"', false);
        $this->api->respond('POST', '/api/v1/certifications', 201, self::certification('laser', 'Laser engraver', ['validityDays' => 365]));
        $this->post('/admin/certifications', [
            'name' => 'Laser engraver', 'description' => 'Safe use.', 'areaDrawn' => '1', 'areaId' => A::id('wood'), 'validityDays' => '365', 'renewalOpensDays' => '', 'renewableDaysAfterExpiry' => '30',
            'renewalMethods' => ['grant', 'refresherProgram', 'grant'], 'removesFromProgramChannel' => '1', 'idempotencyKey' => str_repeat('a', 32),
        ])->assertRedirect('/admin/certifications/'.A::id('laser'));
        $sent = $this->api->callsTo('POST', '/api/v1/certifications')[0];
        $this->assertSame(['name' => 'Laser engraver', 'description' => 'Safe use.', 'areaId' => A::id('wood'), 'validityDays' => 365, 'renewableDaysAfterExpiry' => 30, 'renewalMethods' => ['grant', 'refresherProgram'], 'removesFromProgramChannel' => true], $sent['body']);
        $this->assertSame(str_repeat('a', 32), $sent['headers']['Idempotency-Key'] ?? null);
    }

    public function test_a_figure_that_is_not_a_whole_number_is_refused_on_its_field_and_nothing_is_sent(): void
    {
        $this->signInHolding(['certifications.certification.view', 'certifications.certification.create', 'certifications.certification.delete', 'certifications.certification.edit', 'certifications.certificationDocument.create']);
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([]));

        $response = $this->from('/admin/certifications/new')->post('/admin/certifications', ['name' => 'Laser engraver', 'validityDays' => 'a year', 'idempotencyKey' => str_repeat('b', 32)]);

        $this->assertBackWithRefusal($response, '/admin/certifications/new', 'Some of what you entered is not right.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/certifications'));
    }

    public function test_an_edit_sends_the_tag_it_was_drawn_with_and_a_change_since_is_drawn_in_place_from_the_certification_as_it_stands(): void
    {
        $this->signInHolding(['certifications.certification.view', 'certifications.certification.create', 'certifications.certification.delete', 'certifications.certification.edit', 'certifications.certificationDocument.create']);
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([]));
        $id = A::id('laser');
        $page = 'http://localhost/admin/certifications/'.$id;
        $drawn = self::certification('laser', 'Laser engraver')['etag'];
        $this->api->respond('GET', '/api/v1/certifications/'.$id, 200, self::certification('laser', 'Laser engraver', ['validityDays' => 365]));
        $this->api->respond('PATCH', '/api/v1/certifications/'.$id, 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->respond('GET', '/api/v1/certifications/'.$id, 200, ['etag' => '"r0000000000000000000000000000beef"'] + self::certification('laser', 'Laser engraver', ['validityDays' => 400]));
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([]));

        $this->get($page)->assertOk()->assertSee('<input type="hidden" name="etag" value="'.e($drawn).'">', false);
        $this->call('PATCH', $page, ['name' => 'Laser engraver 2', 'validityDays' => '365', 'drawnValidityDays' => '365', 'fieldsDrawn' => 'drawn', 'etag' => $drawn], [], [], InPlace::pressed(ShowCertification::DETAILS, $page))
            ->assertRedirect($page);

        $this->assertSame($drawn, $this->api->callsTo('PATCH', '/api/v1/certifications/'.$id)[0]['headers']['If-Match'] ?? null);
        $form = $this->get($page)->assertOk();
        $form->assertSeeInOrder(['data-testid="refusal"', 'Someone changed this since you opened it. Open it again and make your change there.'], false);
        $form->assertSee('value="Laser engraver 2"', false)->assertSee('name="drawnValidityDays" value="400"', false)->assertSee('<input type="hidden" name="etag" value="'.e($drawn).'">', false);
    }

    public function test_editing_a_certification_starts_from_it_and_sends_the_validity_only_where_it_changed(): void
    {
        $this->signInHolding(['certifications.certification.view', 'certifications.certification.create', 'certifications.certification.delete', 'certifications.certification.edit', 'certifications.certificationDocument.create']);
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([]));
        $id = A::id('laser');
        $this->api->respond('GET', '/api/v1/certifications/'.$id, 200, self::certification('laser', 'Laser engraver', ['validityDays' => 365, 'renewalMethods' => ['grant'], 'removesFromProgramChannel' => true]));
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([]));

        $form = $this->get('/admin/certifications/'.$id);

        self::assertAdminPage($form);
        $form->assertSee('value="Laser engraver"', false)->assertSee('name="drawnValidityDays" value="365"', false);
        $form->assertSee('value="grant" checked', false)->assertDontSee('name="areaDrawn"', false);
        $form->assertDontSee('name="requiresIdCheck"', false)->assertSee('name="removesFromProgramChannel" value="1" checked', false);
        $this->api->respond('PATCH', '/api/v1/certifications/'.$id, 200, self::certification('laser', 'Laser engraver 2'));
        $this->patch('/admin/certifications/'.$id, ['name' => 'Laser engraver 2', 'description' => '', 'validityDays' => '365', 'drawnValidityDays' => '365', 'renewalOpensDays' => '60', 'renewableDaysAfterExpiry' => '90', 'removesFromProgramChannel' => '0', 'fieldsDrawn' => 'drawn', 'etag' => self::TAG])
            ->assertRedirect('/admin/certifications/'.$id);
        $this->assertSame(['name' => 'Laser engraver 2', 'description' => '', 'renewalOpensDays' => 60, 'renewableDaysAfterExpiry' => 90, 'renewalMethods' => [], 'removesFromProgramChannel' => false], $this->api->callsTo('PATCH', '/api/v1/certifications/'.$id)[0]['body']);
        $this->api->respond('PATCH', '/api/v1/certifications/'.$id, 200, self::certification('laser', 'Laser engraver 2'));
        $this->patch('/admin/certifications/'.$id, ['name' => 'Laser engraver 2', 'validityDays' => '', 'drawnValidityDays' => '365', 'fieldsDrawn' => 'drawn', 'etag' => self::TAG])->assertRedirect('/admin/certifications/'.$id);
        $body = $this->api->callsTo('PATCH', '/api/v1/certifications/'.$id)[1]['body'];
        $this->assertIsArray($body);
        $this->assertArrayHasKey('validityDays', $body);
        $this->assertNull($body['validityDays'], 'Emptied, it never expires.');
    }

    public function test_the_certification_pages_drawn_with_the_view_permission_alone_leave_out_no_control(): void
    {
        $id = A::id('laser');
        $script = function () use ($id): void {
            $this->api->fallback('GET', '/api/v1/certifications', 200, A::list([self::certification('laser', 'Laser engraver')]));
            $this->api->fallback('GET', '/api/v1/certifications/'.$id, 200, self::certification('laser', 'Laser engraver', ['program' => ['id' => A::id('basics'), 'etag' => '"r9655c4ed73af4eb60d53ba3688e9493b"', 'name' => 'Laser basics']]));
            $this->api->fallback('GET', '/api/v1/certificationHoldings', 200, A::list([self::holding('ada', 'ada', 'Ada Member', 'laser', 'Laser engraver', 'current')]));
            $this->api->fallback('GET', '/api/v1/areas', 200, A::list([PlaceScreensTest::area('main', 'Main building')]));
            $this->api->fallback('GET', '/api/v1/areas/'.A::id('main'), 200, ['hardware' => [], 'requirements' => [], 'certifications' => []] + PlaceScreensTest::area('main', 'Main building'));
            $this->api->fallback('GET', '/api/v1/programs', 200, A::list([]));
            $this->api->fallback('GET', '/api/v1/people', 200, A::list([]));
            $this->api->fallback('GET', '/api/v1/directorySyncs', 200, A::list([]));
            $this->api->fallback('GET', '/api/v1/documents', 200, A::list([]));
            $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        };

        $this->assertControlsDisabledNotLeftOut('/admin/certifications', [PermissionKey::CertificationsCertificationView], $script);
        // The catalogue of permissions is read with its own permission, so the group of what it carries is drawn, disabled, to a viewer who may read it.
        $this->assertControlsDisabledNotLeftOut('/admin/certifications/'.$id, [PermissionKey::CertificationsCertificationView, PermissionKey::SystemRoleView], $script, ['grantCertification', 'revokeHolding', 'saveAsNewView', 'listForm', 'apply', 'tourStart', 'discard', 'discardItem']);
        $this->assertControlsDisabledNotLeftOut('/admin/certifications/'.$id.'/holders/new?search=ada', [PermissionKey::CertificationsCertificationHoldingCreate], $script);
    }

    public function test_deleting_a_certification_goes_to_the_list_and_one_still_required_is_refused_in_the_apis_words(): void
    {
        $this->signInHolding(['certifications.certification.view', 'certifications.certification.create', 'certifications.certification.delete', 'certifications.certification.edit', 'certifications.certificationDocument.create']);
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([]));
        $id = A::id('laser');
        $this->api->respond('DELETE', '/api/v1/certifications/'.$id, 200, ['retiredAt' => self::moment()] + self::certification('laser', 'Laser engraver'));
        $this->api->respond('DELETE', '/api/v1/certifications/'.$id, 422, A::refusal('certificationInUse', 'A tool or an area still requires this certification. Remove it there first.'));
        $this->delete('/admin/certifications/'.$id, ['etag' => self::TAG])->assertRedirect('/admin/certifications');
        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/certifications/'.$id));

        $this->api->respond('GET', '/api/v1/certifications/'.$id, 200, self::certification('laser', 'Laser engraver'));
        $this->from('/admin/certifications/'.$id)->delete('/admin/certifications/'.$id, ['etag' => self::TAG])->assertRedirect('/admin/certifications/'.$id);
        $this->get('/admin/certifications/'.$id)->assertSee('A tool or an area still requires this certification. Remove it there first.');
    }

    public function test_grant_from_a_certifications_page_searches_the_roll_and_leads_to_the_persons_form(): void
    {
        $this->signInHolding(['certifications.certification.view', 'certifications.certificationHolding.create', 'members.person.identify', 'members.personList.view']);
        $id = A::id('laser');
        $this->api->fallback('GET', '/api/v1/certifications/'.$id, 200, self::certification('laser', 'Laser engraver'));

        $this->get('/admin/certifications/'.$id.'/holders/new')->assertOk()->assertSee('Name or email')->assertDontSee('data-testid="found"', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people'), 'The roll is searched only once something is typed.');
        $this->api->respond('GET', '/api/v1/people', 200, A::list([A::person('ada', 'Ada Member')]));

        $found = $this->get('/admin/certifications/'.$id.'/holders/new?search=ada');

        self::assertAdminPage($found);
        $found->assertSeeInOrder(['Grant Laser engraver', 'Name or email', 'Ada Member', 'Grant']);
        $found->assertSee('href="http://localhost/admin/people/'.A::id('ada').'/certifications/new?certificationId='.$id.'" data-mh-modal', false);
        $this->assertSame('ada', $this->api->callsTo('GET', '/api/v1/people')[0]['query']['search']);
    }

    public function test_a_granter_who_may_not_search_the_roll_is_drawn_the_search_disabled_and_told_to_grant_from_the_persons_page(): void
    {
        $this->signInHolding(['certifications.certification.view', 'certifications.certificationHolding.create']);
        $id = A::id('laser');
        $this->api->respond('GET', '/api/v1/certifications/'.$id, 200, self::certification('laser', 'Laser engraver'));

        $page = $this->get('/admin/certifications/'.$id.'/holders/new?search=ada');

        $page->assertOk()->assertSee(NoPermission::WORDS.' Open the person&#039;s page and grant it from their Certifications card.', false);
        $this->assertMatchesRegularExpression('#<input [^>]*\bdisabled\b[^>]*data-testid="findPerson"#', (string) $page->getContent());
        PlaceScreensTest::assertDrawnDisabled($page, 'findPersonSend');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people'));
    }

    public function test_granting_offers_the_certifications_not_deleted_and_sends_the_note_through_the_reauthentication(): void
    {
        $this->signInHolding(['members.person.view', 'members.personPhoto.view', 'certifications.certification.view', 'certifications.certificationHolding.create']);
        $personId = A::id('ada');
        $this->api->respond('GET', '/api/v1/people/'.$personId, 200, A::person('ada', 'Ada Member'));
        $this->api->respond('GET', '/api/v1/certifications', 200, A::list([
            self::certification('laser', 'Laser engraver', ['validityDays' => 365]),
            self::certification('orient', 'Orientation'),
            ['retiredAt' => self::moment()] + self::certification('old', 'Old lathe'),
        ]));

        $form = $this->get('/admin/people/'.$personId.'/certifications/new?certificationId='.A::id('laser'));

        self::assertAdminPage($form);
        $form->assertSeeInOrder(['Grant certification', 'For Ada Member.', 'Certification', 'Laser engraver (365 days)', 'Note', 'Grant it']);
        $form->assertSee('value="'.A::id('laser').'" selected', false)->assertSee('name="fromCertification" value="1"', false)->assertSee('name="idempotencyKey"', false);
        $form->assertSee('Orientation')->assertDontSee('Old lathe');
        $granted = self::holding('adaLaser', 'ada', 'Ada Member', 'laser', 'Laser engraver', 'current');
        $formPath = '/admin/people/'.$personId.'/certifications/new?certificationId='.A::id('laser');
        $action = '/admin/people/'.$personId.'/certifications';
        $this->sendThroughReauthentication('POST', '/api/v1/people/'.$personId.'/certificationHoldings', 200, $granted, $formPath, 'POST', $action,
            ['certificationId' => A::id('laser'), 'note' => 'Showed safe start-up.', 'idempotencyKey' => str_repeat('c', 32)], 'grantCertification', ['personId' => $personId])
            ->assertRedirect('/admin/people/'.$personId.'#access');
        $sent = $this->api->callsTo('POST', '/api/v1/people/'.$personId.'/certificationHoldings');
        $this->assertSame(['certificationId' => A::id('laser'), 'note' => 'Showed safe start-up.'], $sent[1]['body']);
        $this->assertSame(str_repeat('c', 32), $sent[1]['headers']['Idempotency-Key'] ?? null, 'The sending after the reauthentication carries the same key.');
    }

    public function test_a_granter_who_may_not_see_the_person_is_drawn_the_form_for_this_person_and_one_not_found_is_refused(): void
    {
        $this->signInHolding(['certifications.certification.view', 'certifications.certificationHolding.create']);
        $personId = A::id('ada');
        $this->api->respond('GET', '/api/v1/people/'.$personId, 403, A::refusal('permissionMissing', 'You do not have permission to see this person.'));
        $this->api->respond('GET', '/api/v1/certifications', 200, A::list([self::certification('laser', 'Laser engraver', ['validityDays' => 365])]));

        $form = $this->get('/admin/people/'.$personId.'/certifications/new')->assertOk();

        $form->assertSeeInOrder(['Grant certification', 'For this person.', 'Laser engraver (365 days)', 'Grant it']);
        $form->assertSee('action="http://localhost/admin/people/'.$personId.'/certifications"', false);
        $form->assertDontSee('You do not have permission to see this person.');

        $missing = A::id('nobody');
        $this->api->respond('GET', '/api/v1/people/'.$missing, 404, A::refusal('notFound', 'There is no such person.'));
        $this->get('/admin/people/'.$missing.'/certifications/new')->assertSee('There is no such person.')->assertDontSee('For this person.');
    }

    public function test_a_grant_opened_from_the_certifications_page_goes_back_there(): void
    {
        $this->signInHolding(['members.person.view', 'members.personPhoto.view', 'certifications.certification.view', 'certifications.certificationHolding.create']);
        $personId = A::id('ada');
        $this->api->respond('POST', '/api/v1/people/'.$personId.'/certificationHoldings', 200, self::holding('adaLaser', 'ada', 'Ada Member', 'laser', 'Laser engraver', 'current'));

        $this->post('/admin/people/'.$personId.'/certifications', ['certificationId' => A::id('laser'), 'note' => 'Checked.', 'fromCertification' => '1', 'idempotencyKey' => str_repeat('e', 32)])
            ->assertRedirect('/admin/certifications/'.A::id('laser'));
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/people/'.$personId.'/certificationHoldings'));
    }

    public function test_a_refused_grant_goes_back_to_its_form_in_the_apis_words(): void
    {
        $this->signInHolding(['members.person.view', 'members.personPhoto.view', 'certifications.certification.view', 'certifications.certificationHolding.create']);
        $personId = A::id('ada');
        $this->api->respond('POST', '/api/v1/people/'.$personId.'/certificationHoldings', 409, A::refusal('certificationHeld', 'They hold it already, and it is not yet due for renewal.'));
        $this->api->respond('GET', '/api/v1/people/'.$personId, 200, A::person('ada', 'Ada Member'));
        $this->api->respond('GET', '/api/v1/certifications', 200, A::list([self::certification('laser', 'Laser engraver')]));

        $response = $this->post('/admin/people/'.$personId.'/certifications', ['certificationId' => A::id('laser'), 'note' => 'Again.', 'idempotencyKey' => str_repeat('d', 32)]);

        $this->assertBackWithRefusal($response, '/admin/people/'.$personId.'/certifications/new', 'They hold it already, and it is not yet due for renewal.');
    }

    public function test_a_grant_refused_for_missing_requirements_grants_nothing_and_draws_the_warning_with_each_one_and_grant_anyway(): void
    {
        $this->signInHolding(['members.person.view', 'members.personPhoto.view', 'certifications.certification.view', 'certifications.certificationHolding.create']);
        $personId = A::id('ada');
        $this->api->respond('POST', '/api/v1/people/'.$personId.'/certificationHoldings', 422, self::requirementsNotMet());
        $this->scriptTheFormAgain($personId);

        $response = $this->post('/admin/people/'.$personId.'/certifications', ['certificationId' => A::id('laser'), 'note' => 'Showed safe start-up.', 'idempotencyKey' => str_repeat('d', 32)]);

        $response->assertRedirect('/admin/people/'.$personId.'/certifications/new')->assertSessionMissing(AdminFeedback::DONE);
        $sent = $this->api->callsTo('POST', '/api/v1/people/'.$personId.'/certificationHoldings');
        $this->assertCount(1, $sent);
        $this->assertSame(['certificationId' => A::id('laser'), 'note' => 'Showed safe start-up.'], $sent[0]['body'], 'The first press sends no override.');
        $form = $this->get('/admin/people/'.$personId.'/certifications/new')->assertOk();
        $this->assertSame(['certificationId' => A::id('laser')], $this->api->callsTo('GET', '/api/v1/people/'.$personId.'/requirements')[0]['query']);
        $form->assertSeeInOrder(['data-testid="unmetRequirements"', 'Ada Member doesn&#039;t have everything Laser engraver requires.',
            'Shop rules signed', '(Required by Laser engraver)', 'An ID check', '(Required by the area Wood shop)', 'An access card or a scanned QR badge', '(Required by the area Wood shop)',
            'Grant anyway grants it without them, and the grant records what was missing.',
            'This warning is about Laser engraver alone. Another certification is granted only where Ada Member has what it requires.', 'Showed safe start-up.', 'Cancel', 'Grant anyway'], false);
        $form->assertDontSee('Lathe rules')->assertDontSee('data-testid="refusal"', false);
        $form->assertSee('name="overrideUnmetRequirements" value="'.A::id('laser').'"', false);
        $form->assertSee('data-mh-shown-when="certificationId:'.A::id('laser').'">', false);
        $form->assertSee('<button type="submit" class="btn btn-primary" data-mh-shown-when="certificationId:'.A::id('laser').'">Grant anyway</button>', false);
        $form->assertSee('<button type="submit" class="btn btn-primary" data-testid="grantPlain" data-mh-shown-when="certificationId:'.A::id('lathe').' " hidden>Grant it</button>', false);
        $form->assertSee('name="idempotencyKey"', false)->assertDontSee('name="idempotencyKey" value="'.str_repeat('d', 32).'"', false);
    }

    public function test_grant_anyway_after_the_warning_sends_the_override_with_what_was_typed_once_and_says_what_it_was_granted_without(): void
    {
        $this->signInHolding(['members.person.view', 'members.personPhoto.view', 'certifications.certification.view', 'certifications.certificationHolding.create']);
        $personId = A::id('ada');
        $this->drawTheWarning($personId);
        $granted = self::holding('adaLaser', 'ada', 'Ada Member', 'laser', 'Laser engraver', 'current', ['unmetRequirements' => [self::unmetAgreement(), ['type' => 'identityCheck', 'document' => null, 'accepts' => null]]]);
        $this->api->respond('POST', '/api/v1/people/'.$personId.'/certificationHoldings', 200, $granted);
        $this->api->respond('POST', '/api/v1/people/'.$personId.'/certificationHoldings', 200, $granted);
        $anyway = ['certificationId' => A::id('laser'), 'note' => 'Showed safe start-up.', 'overrideUnmetRequirements' => A::id('laser'), 'fromCertification' => '1', 'idempotencyKey' => str_repeat('e', 32)];

        $this->post('/admin/people/'.$personId.'/certifications', $anyway)
            ->assertRedirect('/admin/certifications/'.A::id('laser'))
            ->assertSessionMissing(AdminFeedback::DONE);
        $this->post('/admin/people/'.$personId.'/certifications', ['idempotencyKey' => str_repeat('f', 32)] + $anyway);

        $sent = $this->api->callsTo('POST', '/api/v1/people/'.$personId.'/certificationHoldings');
        $this->assertCount(3, $sent);
        $this->assertSame(['certificationId' => A::id('laser'), 'note' => 'Showed safe start-up.', 'overrideUnmetRequirements' => true], $sent[1]['body']);
        $this->assertSame(str_repeat('e', 32), $sent[1]['headers']['Idempotency-Key'] ?? null);
        $this->assertSame(['certificationId' => A::id('laser'), 'note' => 'Showed safe start-up.'], $sent[2]['body'], 'The warning is used once: a second sending is a plain grant.');
    }

    public function test_a_hand_made_first_press_carrying_the_override_sends_a_plain_grant(): void
    {
        $this->signInHolding(['members.person.view', 'members.personPhoto.view', 'certifications.certification.view', 'certifications.certificationHolding.create']);
        $personId = A::id('ada');
        $this->api->respond('POST', '/api/v1/people/'.$personId.'/certificationHoldings', 200, self::holding('adaLaser', 'ada', 'Ada Member', 'laser', 'Laser engraver', 'current'));

        $this->post('/admin/people/'.$personId.'/certifications', ['certificationId' => A::id('laser'), 'note' => 'Checked.', 'overrideUnmetRequirements' => A::id('laser'), 'idempotencyKey' => str_repeat('e', 32)])
            ->assertRedirect('/admin/people/'.$personId.'#access');

        $this->assertSame(['certificationId' => A::id('laser'), 'note' => 'Checked.'], $this->api->callsTo('POST', '/api/v1/people/'.$personId.'/certificationHoldings')[0]['body']);
    }

    public function test_a_warning_drawn_for_one_person_sends_no_override_for_another(): void
    {
        $this->signInHolding(['members.person.view', 'members.personPhoto.view', 'certifications.certification.view', 'certifications.certificationHolding.create']);
        $this->drawTheWarning(A::id('ada'));
        $otherId = A::id('bo');
        $this->api->respond('POST', '/api/v1/people/'.$otherId.'/certificationHoldings', 200, self::holding('boLaser', 'bo', 'Bo Member', 'laser', 'Laser engraver', 'current'));

        $this->post('/admin/people/'.$otherId.'/certifications', ['certificationId' => A::id('laser'), 'note' => 'Checked.', 'overrideUnmetRequirements' => A::id('laser'), 'idempotencyKey' => str_repeat('e', 32)]);

        $this->assertSame(['certificationId' => A::id('laser'), 'note' => 'Checked.'], $this->api->callsTo('POST', '/api/v1/people/'.$otherId.'/certificationHoldings')[0]['body']);
    }

    public function test_grant_anyway_offered_for_one_certification_sends_no_override_once_another_is_chosen(): void
    {
        $this->signInHolding(['members.person.view', 'members.personPhoto.view', 'certifications.certification.view', 'certifications.certificationHolding.create']);
        $personId = A::id('ada');
        $this->drawTheWarning($personId);
        $this->api->respond('POST', '/api/v1/people/'.$personId.'/certificationHoldings', 200, self::holding('adaLathe', 'ada', 'Ada Member', 'lathe', 'Wood lathe', 'current'));

        $this->post('/admin/people/'.$personId.'/certifications', ['certificationId' => A::id('lathe'), 'note' => 'Checked.', 'overrideUnmetRequirements' => A::id('laser'), 'idempotencyKey' => str_repeat('e', 32)])
            ->assertRedirect('/admin/people/'.$personId.'#access')->assertSessionMissing(AdminFeedback::DONE);
        $this->assertSame(['certificationId' => A::id('lathe'), 'note' => 'Checked.'], $this->api->callsTo('POST', '/api/v1/people/'.$personId.'/certificationHoldings')[1]['body']);
    }

    public function test_grant_anyway_through_the_reauthentication_sends_the_override_both_times(): void
    {
        $this->signInHolding(['members.person.view', 'members.personPhoto.view', 'certifications.certification.view', 'certifications.certificationHolding.create']);
        $personId = A::id('ada');
        $this->drawTheWarning($personId);
        $grants = '/api/v1/people/'.$personId.'/certificationHoldings';
        $this->api->respond('POST', $grants, 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->respond('POST', $grants, 200, self::holding('adaLaser', 'ada', 'Ada Member', 'laser', 'Laser engraver', 'current', ['unmetRequirements' => [self::unmetAgreement()]]));
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());
        $this->api->respond('POST', '/api/v1/frontendReauthentications/'.A::id('reauthentication').'/answers', 204, null);
        $formPath = '/admin/people/'.$personId.'/certifications/new';
        $action = '/admin/people/'.$personId.'/certifications';

        $this->from($formPath)->post($action, ['certificationId' => A::id('laser'), 'note' => 'Showed safe start-up.', 'overrideUnmetRequirements' => A::id('laser'), 'idempotencyKey' => str_repeat('e', 32)])
            ->assertRedirect($formPath);
        $state = session(Reauthentications::DIALOG_KEY)['state'] ?? null;
        $this->assertIsString($state);
        $this->from($formPath)->post($action, [Reauthentications::STATE_FIELD => $state, Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456'])
            ->assertRedirect('/admin/people/'.$personId.'#access')->assertSessionMissing(AdminFeedback::DONE);

        $sent = $this->api->callsTo('POST', $grants);
        $this->assertCount(3, $sent);
        $this->assertSame(['certificationId' => A::id('laser'), 'note' => 'Showed safe start-up.', 'overrideUnmetRequirements' => true], $sent[1]['body']);
        $this->assertSame($sent[1]['body'], $sent[2]['body'], 'The kept form is sent again with the override after the reauthentication.');
    }

    public function test_grant_anyway_whose_answer_is_lost_offers_it_again_with_the_same_key_and_the_same_override(): void
    {
        $this->signInHolding(['members.person.view', 'members.personPhoto.view', 'certifications.certification.view', 'certifications.certificationHolding.create']);
        $personId = A::id('ada');
        $this->drawTheWarning($personId);
        $this->api->respond('POST', '/api/v1/people/'.$personId.'/certificationHoldings', 503, A::refusal('unavailable', 'The member system is not answering. Try again in a moment.'));
        $this->scriptTheFormAgain($personId);
        $this->api->respond('POST', '/api/v1/people/'.$personId.'/certificationHoldings', 200, self::holding('adaLaser', 'ada', 'Ada Member', 'laser', 'Laser engraver', 'current', ['unmetRequirements' => [self::unmetAgreement()]]));
        $anyway = ['certificationId' => A::id('laser'), 'note' => 'Showed safe start-up.', 'overrideUnmetRequirements' => A::id('laser'), 'idempotencyKey' => str_repeat('e', 32)];

        $this->post('/admin/people/'.$personId.'/certifications', $anyway)->assertRedirect('/admin/people/'.$personId.'/certifications/new');
        $form = $this->get('/admin/people/'.$personId.'/certifications/new')->assertOk();

        $form->assertSeeInOrder(['data-testid="refusal"', 'The member system is not answering. Try again in a moment.', 'Ada Member doesn&#039;t have everything Laser engraver requires.', 'Shop rules signed', 'Grant anyway'], false);
        $form->assertSee('name="overrideUnmetRequirements" value="'.A::id('laser').'"', false)->assertSee('name="idempotencyKey" value="'.str_repeat('e', 32).'"', false);
        $this->post('/admin/people/'.$personId.'/certifications', $anyway)->assertSessionMissing(AdminFeedback::DONE);
        $sent = $this->api->callsTo('POST', '/api/v1/people/'.$personId.'/certificationHoldings');
        $this->assertCount(3, $sent);
        $this->assertSame($sent[1]['body'], $sent[2]['body'], 'The press after the lost answer repeats the same sending.');
        $this->assertSame(str_repeat('e', 32), $sent[2]['headers']['Idempotency-Key'] ?? null);
        $this->assertTrue($sent[2]['body']['overrideUnmetRequirements'] ?? false);
    }

    public function test_grant_anyway_refused_to_a_caller_who_may_not_says_so_and_draws_it_disabled_with_no_way_to_send_it_again(): void
    {
        $this->signInHolding(['members.person.view', 'members.personPhoto.view', 'certifications.certification.view', 'certifications.certificationHolding.create']);
        $personId = A::id('ada');
        $this->drawTheWarning($personId);
        $this->api->respond('POST', '/api/v1/people/'.$personId.'/certificationHoldings', 422, A::refusal('permissionNotHeld', 'You can\'t grant past missing requirements. An admin who grants certifications through their role can.'));
        $this->scriptTheFormAgain($personId);

        $this->post('/admin/people/'.$personId.'/certifications', ['certificationId' => A::id('laser'), 'note' => 'Showed safe start-up.', 'overrideUnmetRequirements' => A::id('laser'), 'idempotencyKey' => str_repeat('e', 32)])
            ->assertRedirect('/admin/people/'.$personId.'/certifications/new')->assertSessionMissing(AdminFeedback::DONE);
        $form = $this->get('/admin/people/'.$personId.'/certifications/new')->assertOk();

        $form->assertSeeInOrder(['data-testid="refusal"', 'You can&#039;t grant past missing requirements. An admin who grants certifications through their role can.',
            'Ada Member doesn&#039;t have everything Laser engraver requires.', 'Shop rules signed', 'Cancel'], false);
        $form->assertSee('<button type="button" class="btn btn-outline-secondary" disabled title="'.e(ShowGrantCertification::NO_OVERRIDE).'" data-testid="modalSave" data-mh-shown-when="certificationId:'.A::id('laser').'">Grant anyway<span class="visually-hidden">, '.e(ShowGrantCertification::NO_OVERRIDE).'</span></button>', false);
        $form->assertDontSee('name="overrideUnmetRequirements"', false)->assertDontSee('<button type="submit" class="btn btn-primary" data-mh', false)
            ->assertDontSee('Grant anyway grants it without them');
    }

    public function test_grant_anyway_refused_for_any_other_reason_comes_back_as_a_plain_grant(): void
    {
        $this->signInHolding(['members.person.view', 'members.personPhoto.view', 'certifications.certification.view', 'certifications.certificationHolding.create']);
        $personId = A::id('ada');
        $this->drawTheWarning($personId);
        $this->api->respond('POST', '/api/v1/people/'.$personId.'/certificationHoldings', 409, A::refusal('certificationHeld', 'They hold it already, and it is not yet due for renewal.'));
        $this->api->respond('GET', '/api/v1/people/'.$personId, 200, A::person('ada', 'Ada Member'));
        $this->api->respond('GET', '/api/v1/certifications', 200, A::list([self::certification('laser', 'Laser engraver')]));

        $this->post('/admin/people/'.$personId.'/certifications', ['certificationId' => A::id('laser'), 'note' => 'Again.', 'overrideUnmetRequirements' => A::id('laser'), 'idempotencyKey' => str_repeat('e', 32)]);
        $form = $this->get('/admin/people/'.$personId.'/certifications/new')->assertOk();

        $form->assertSee('They hold it already, and it is not yet due for renewal.');
        $form->assertDontSee('name="overrideUnmetRequirements"', false)->assertDontSee('data-testid="unmetRequirements"', false)->assertSee('<button type="submit" class="btn btn-primary">Grant it</button>', false);
    }

    public function test_a_grant_refused_for_missing_requirements_that_cannot_be_read_is_shown_in_the_apis_words_with_grant_it(): void
    {
        $this->signInHolding(['members.person.view', 'members.personPhoto.view', 'certifications.certification.view', 'certifications.certificationHolding.create']);
        $personId = A::id('ada');
        $this->api->respond('POST', '/api/v1/people/'.$personId.'/certificationHoldings', 422, self::requirementsNotMet());
        $this->api->respond('GET', '/api/v1/people/'.$personId, 200, A::person('ada', 'Ada Member'));
        $this->api->respond('GET', '/api/v1/certifications', 200, A::list([self::certification('laser', 'Laser engraver')]));
        $this->api->respond('GET', '/api/v1/people/'.$personId.'/requirements', 503, A::refusal('unavailable', 'The member system is not answering.'));

        $response = $this->post('/admin/people/'.$personId.'/certifications', ['certificationId' => A::id('laser'), 'note' => 'Again.', 'idempotencyKey' => str_repeat('d', 32)]);

        $this->assertBackWithRefusal($response, '/admin/people/'.$personId.'/certifications/new', 'You can\'t grant Laser engraver until this person has: Shop rules signed, an ID check.');
        $form = $this->get('/admin/people/'.$personId.'/certifications/new');
        $form->assertDontSee('data-testid="unmetRequirements"', false)->assertDontSee('name="overrideUnmetRequirements"', false)->assertSee('<button type="submit" class="btn btn-primary">Grant it</button>', false);
    }

    public function test_a_grant_refused_for_missing_requirements_that_the_read_finds_met_is_shown_in_the_apis_words_with_grant_it(): void
    {
        $this->signInHolding(['members.person.view', 'members.personPhoto.view', 'certifications.certification.view', 'certifications.certificationHolding.create']);
        $personId = A::id('ada');
        $this->api->respond('POST', '/api/v1/people/'.$personId.'/certificationHoldings', 422, self::requirementsNotMet());
        $this->scriptTheFormAgain($personId, shopRulesMet: true, areaMet: true);

        $this->post('/admin/people/'.$personId.'/certifications', ['certificationId' => A::id('laser'), 'note' => 'Again.', 'idempotencyKey' => str_repeat('d', 32)]);
        $form = $this->get('/admin/people/'.$personId.'/certifications/new')->assertOk();

        $form->assertSee('You can&#039;t grant Laser engraver until this person has: Shop rules signed, an ID check.', false);
        $form->assertDontSee('data-testid="unmetRequirements"', false)->assertDontSee('name="overrideUnmetRequirements"', false)->assertDontSee('Grant anyway')
            ->assertSee('<button type="submit" class="btn btn-primary">Grant it</button>', false);
    }

    public function test_a_warning_lists_what_the_read_gives_and_the_grant_says_what_was_in_fact_passed(): void
    {
        $this->signInHolding(['members.person.view', 'members.personPhoto.view', 'certifications.certification.view', 'certifications.certificationHolding.create']);
        $personId = A::id('ada');
        $this->api->respond('POST', '/api/v1/people/'.$personId.'/certificationHoldings', 422, self::requirementsNotMet());
        $this->scriptTheFormAgain($personId, areaMet: true);
        $this->post('/admin/people/'.$personId.'/certifications', ['certificationId' => A::id('laser'), 'note' => 'Again.', 'idempotencyKey' => str_repeat('d', 32)]);

        $form = $this->get('/admin/people/'.$personId.'/certifications/new')->assertOk();

        $this->assertSame(1, substr_count((string) $form->getContent(), 'data-testid="unmetRequirement"'));
        $form->assertSee('Shop rules signed')->assertDontSee('<li data-testid="unmetRequirement">An ID check', false);
        $this->api->forgetResponses();
        $this->api->respond('POST', '/api/v1/people/'.$personId.'/certificationHoldings', 200, self::holding('adaLaser', 'ada', 'Ada Member', 'laser', 'Laser engraver', 'current', ['unmetRequirements' => [self::unmetAgreement(), ['type' => 'identityCheck', 'document' => null, 'accepts' => null]]]));
        $this->post('/admin/people/'.$personId.'/certifications', ['certificationId' => A::id('laser'), 'note' => 'Again.', 'overrideUnmetRequirements' => A::id('laser'), 'idempotencyKey' => str_repeat('e', 32)])
            ->assertSessionMissing(AdminFeedback::DONE);
    }

    public function test_a_holder_granted_past_requirements_says_what_without_and_one_granted_with_them_met_says_nothing(): void
    {
        $this->signInHolding(['certifications.certification.view', 'certifications.certificationHolding.view', 'certifications.certificationHolding.create']);
        $id = A::id('laser');
        $this->api->respond('GET', '/api/v1/certifications/'.$id, 200, self::certification('laser', 'Laser engraver'));
        $this->api->respond('GET', '/api/v1/certificationHoldings', 200, A::list([
            self::holding('ada', 'ada', 'Ada Member', 'laser', 'Laser engraver', 'current', ['unmetRequirements' => [self::unmetAgreement(), ['type' => 'credential', 'document' => null, 'accepts' => 'accessCard']]]),
            self::holding('bo', 'bo', 'Bo Member', 'laser', 'Laser engraver', 'current'),
        ]));

        $page = $this->get('/admin/certifications/'.$id)->assertOk();

        $page->assertSeeInOrder(['Ada Member', 'data-testid="holderGrantedWithout">Granted without: Shop rules signed, an access card</div>', 'Bo Member'], false);
        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-testid="holderGrantedWithout"'), 'A grant with every requirement met says nothing.');
    }

    public function test_revoking_sends_the_reason_and_goes_back_to_the_holders_access_section(): void
    {
        $this->signInHolding(['certifications.certificationHolding.view', 'certifications.certificationHolding.revoke']);
        $id = A::id('adaLaser');
        $holding = self::holding('adaLaser', 'ada', 'Ada Member', 'laser', 'Laser engraver', 'current');
        $this->api->respond('GET', '/api/v1/certificationHoldings/'.$id, 200, $holding);

        $form = $this->get('/admin/certificationHoldings/'.$id.'/revoke');

        self::assertAdminPage($form);
        $form->assertSeeInOrder(['Revoke Laser engraver', 'From Ada Member.', 'It stops opening anything at once.', 'Reason', 'Revoke it']);
        $form->assertDontSee('name="fromCertification"', false);
        $this->api->respond('POST', '/api/v1/certificationHoldings/'.$id.'/revoke', 200, ['state' => 'revoked', 'revocation' => ['revokedAt' => self::moment(), 'revokedBy' => null, 'reason' => 'Left it running.']] + $holding);
        $this->put('/admin/certificationHoldings/'.$id.'/revocation', ['reason' => 'Left it running.', 'etag' => self::TAG])->assertRedirect('/admin/people/'.A::id('ada').'#access');
        $this->assertSame(['reason' => 'Left it running.'], $this->api->callsTo('POST', '/api/v1/certificationHoldings/'.$id.'/revoke')[0]['body']);
    }

    public function test_revoking_from_the_certifications_page_goes_back_there_and_a_refusal_is_shown_on_the_form(): void
    {
        $this->signInHolding(['certifications.certificationHolding.view', 'certifications.certificationHolding.revoke']);
        $id = A::id('adaLaser');
        $holding = self::holding('adaLaser', 'ada', 'Ada Member', 'laser', 'Laser engraver', 'current');
        $this->api->fallback('GET', '/api/v1/certificationHoldings/'.$id, 200, $holding);
        $this->get('/admin/certificationHoldings/'.$id.'/revoke?from=certification')->assertOk()->assertSee('name="fromCertification" value="1"', false);
        $this->api->respond('POST', '/api/v1/certificationHoldings/'.$id.'/revoke', 200, ['state' => 'revoked', 'revocation' => ['revokedAt' => self::moment(), 'revokedBy' => null, 'reason' => 'Unsafe.']] + $holding);
        $this->api->respond('POST', '/api/v1/certificationHoldings/'.$id.'/revoke', 400, A::refusal('invalidArgument', 'Some of what you entered is not right.', ['reason' => 'Say why it is revoked.']));
        $this->put('/admin/certificationHoldings/'.$id.'/revocation', ['reason' => 'Unsafe.', 'fromCertification' => '1', 'etag' => self::TAG])->assertRedirect('/admin/certifications/'.A::id('laser'));

        $response = $this->put('/admin/certificationHoldings/'.$id.'/revocation', ['reason' => '', 'fromCertification' => '1', 'etag' => self::TAG]);
        $this->assertBackWithRefusal($response, '/admin/certificationHoldings/'.$id.'/revoke?from=certification', 'Some of what you entered is not right.');
    }

    public function test_a_tools_requires_card_lists_its_own_and_those_from_above_and_offers_add_and_remove_to_a_manager(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.create', 'access.tool.delete', 'access.tool.edit', 'certifications.certification.view']);
        $id = A::id('laser');
        $this->api->respond('GET', '/api/v1/tools/'.$id, 200, ['certifications' => [
            ['certification' => ['id' => A::id('cert'), 'etag' => '"r53946b304c31266196d858c9c241c889"', 'name' => 'Laser engraver'], 'required' => true, 'area' => null],
            ['certification' => ['id' => A::id('orient'), 'etag' => '"rf5c4c50fcc59095aea7a57ebb8da8b86"', 'name' => 'Orientation'], 'required' => true, 'area' => ['id' => A::id('main'), 'etag' => '"r34eab55e5234f89710f40a65c3b5e0e9"', 'name' => 'Main building']],
        ]] + PlaceScreensTest::tool('laser', 'Laser engraver'));

        $page = $this->get('/admin/tools/'.$id);

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Facts', 'Requires', 'Add', 'Certification', 'From', 'Laser engraver', 'This tool', 'Remove', 'Orientation', 'Required by Main building', 'Hardware']);
        $page->assertSee('href="http://localhost/admin/tools/'.$id.'/requirements/new" data-mh-modal data-mh-target="placeHead placeRequires" data-testid="addRequirement"', false);
        $page->assertSee('href="http://localhost/admin/certifications/'.A::id('cert').'"', false);
        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-testid="removeRequirement"'), 'One from an area above is that area\'s, and offers no Remove.');
        $page->assertSee('action="http://localhost/admin/tools/'.$id.'/requirements/'.A::id('cert').'"', false);
    }

    public function test_a_viewer_of_a_tool_sees_what_it_requires_and_is_drawn_add_disabled_and_a_tool_read_without_them_draws_no_card(): void
    {
        $this->signInHolding(['access.tool.view']);
        $id = A::id('laser');
        $this->api->respond('GET', '/api/v1/tools/'.$id, 200, ['certifications' => []] + PlaceScreensTest::tool('laser', 'Laser engraver'));
        $this->api->respond('GET', '/api/v1/tools/'.$id, 200, PlaceScreensTest::tool('laser', 'Laser engraver'));
        $page = $this->get('/admin/tools/'.$id);
        $page->assertSee('This tool requires no certification.')->assertDontSee('/requirements/new"', false);
        PlaceScreensTest::assertDrawnDisabled($page, 'addRequirement');

        $this->get('/admin/tools/'.$id)->assertDontSee('data-testid="placeRequires"', false);
    }

    public function test_an_areas_requires_card_says_of_each_whether_it_is_required(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit']);
        $id = A::id('wood');
        $this->api->respond('GET', '/api/v1/areas/'.$id, 200, ['hardware' => [], 'requirements' => [], 'certifications' => [
            ['certification' => ['id' => A::id('saw'), 'etag' => '"red454e0a4057fae18ccb8bb06cca4564"', 'name' => 'Track saw'], 'required' => false, 'area' => null],
            ['certification' => ['id' => A::id('shop'), 'etag' => '"r57f596c0fb51338789406c203a9062c0"', 'name' => 'Wood shop basics'], 'required' => true, 'area' => null],
            ['certification' => ['id' => A::id('orient'), 'etag' => '"rf5c4c50fcc59095aea7a57ebb8da8b86"', 'name' => 'Orientation'], 'required' => true, 'area' => ['id' => A::id('main'), 'etag' => '"r34eab55e5234f89710f40a65c3b5e0e9"', 'name' => 'Main building']],
        ]] + PlaceScreensTest::area('wood', 'Wood shop', parent: 'main'));
        $this->api->respond('GET', '/api/v1/areas', 200, A::list([PlaceScreensTest::area('main', 'Main building'), PlaceScreensTest::area('wood', 'Wood shop', parent: 'main')]));

        $page = $this->get('/admin/areas/'.$id);

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Requires', 'Certification', 'Required', 'Track saw', 'No', 'Wood shop basics', 'Yes', 'Orientation', 'Yes, by Main building', 'A person who holds one attached here']);
        $page->assertDontSee('href="http://localhost/admin/certifications/', false);
        $this->assertSame(2, substr_count((string) $page->getContent(), 'data-testid="removeRequirement"'));
    }

    public function test_adding_a_certification_to_a_tool_sends_its_list_whole_through_the_reauthentication(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.create', 'access.tool.delete', 'access.tool.edit', 'certifications.certification.view']);
        $id = A::id('laser');
        $tool = ['certifications' => [['certification' => ['id' => A::id('cert'), 'etag' => '"r53946b304c31266196d858c9c241c889"', 'name' => 'Laser engraver'], 'required' => true, 'area' => null]]] + PlaceScreensTest::tool('laser', 'Laser engraver');
        $this->api->fallback('GET', '/api/v1/tools/'.$id, 200, $tool);
        $this->api->respond('GET', '/api/v1/certifications', 200, A::list([
            self::certification('cert', 'Laser engraver'), self::certification('fire', 'Fire safety'), ['retiredAt' => self::moment()] + self::certification('old', 'Old lathe'),
        ]));

        $form = $this->get('/admin/tools/'.$id.'/requirements/new');

        self::assertAdminPage($form);
        $form->assertSeeInOrder(['Add a certification to Laser engraver', 'A person must hold it', 'Certification', 'Fire safety (The whole organization)', 'Add it']);
        $form->assertDontSee('Old lathe')->assertDontSee('value="'.A::id('cert').'"', false)->assertDontSee('name="required"', false);
        $this->sendThroughReauthentication('PUT', '/api/v1/tools/'.$id.'/requirements', 200, $tool, '/admin/tools/'.$id.'/requirements/new', 'POST', '/admin/tools/'.$id.'/requirements',
            ['certificationId' => A::id('fire'), 'etag' => self::TAG], 'setToolRequirements', ['toolId' => $id])
            ->assertRedirect('/admin/tools/'.$id);
        $this->assertSame(['certificationIds' => [A::id('cert'), A::id('fire')]], $this->api->callsTo('PUT', '/api/v1/tools/'.$id.'/requirements')[1]['body']);
    }

    public function test_adding_a_required_certification_to_an_area_and_removing_one_each_send_its_list_whole(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit', 'certifications.certification.view']);
        $id = A::id('main');
        $area = ['requirements' => [], 'certifications' => [['certification' => ['id' => A::id('shop'), 'etag' => '"r57f596c0fb51338789406c203a9062c0"', 'name' => 'Shop safety'], 'required' => false, 'area' => null]]] + PlaceScreensTest::area('main', 'Main building');
        $this->api->fallback('GET', '/api/v1/areas/'.$id, 200, $area);
        $this->api->respond('GET', '/api/v1/certifications', 200, A::list([self::certification('orient', 'Orientation')]));

        $this->get('/admin/areas/'.$id.'/requirements/new')->assertOk()->assertSee('name="required" value="1"', false)->assertSee('A person who holds it, or one attached to anything inside this area, may come in.');
        $this->api->respond('PUT', '/api/v1/areas/'.$id.'/requirements', 200, $area);
        $this->api->respond('PUT', '/api/v1/areas/'.$id.'/requirements', 200, $area);
        $this->post('/admin/areas/'.$id.'/requirements', ['certificationId' => A::id('orient'), 'required' => '1', 'etag' => self::TAG])->assertRedirect('/admin/areas/'.$id);
        $this->assertSame(['certifications' => [['certificationId' => A::id('shop'), 'required' => false], ['certificationId' => A::id('orient'), 'required' => true]]], $this->api->callsTo('PUT', '/api/v1/areas/'.$id.'/requirements')[0]['body']);

        $this->delete('/admin/areas/'.$id.'/requirements/'.A::id('shop'), ['etag' => self::TAG])->assertRedirect('/admin/areas/'.$id);
        $this->assertSame(['certifications' => []], $this->api->callsTo('PUT', '/api/v1/areas/'.$id.'/requirements')[1]['body']);
    }

    public function test_a_refused_requirement_is_shown_on_its_form_in_the_apis_words(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.create', 'access.tool.delete', 'access.tool.edit', 'certifications.certification.view']);
        $id = A::id('laser');
        $this->api->fallback('GET', '/api/v1/tools/'.$id, 200, ['certifications' => []] + PlaceScreensTest::tool('laser', 'Laser engraver'));
        $this->api->respond('PUT', '/api/v1/tools/'.$id.'/requirements', 422, A::refusal('unknownReference', 'That certification was not found.', ['certificationIds' => 'Choose another certification.']));
        $this->api->respond('GET', '/api/v1/certifications', 200, A::list([self::certification('fire', 'Fire safety')]));

        $response = $this->post('/admin/tools/'.$id.'/requirements', ['certificationId' => A::id('gone'), 'etag' => self::TAG]);

        $this->assertBackWithRefusal($response, '/admin/tools/'.$id.'/requirements/new', 'That certification was not found.');
    }

    public function test_a_refused_delete_in_place_is_drawn_beside_delete_in_the_apis_words(): void
    {
        $this->signInHolding(['certifications.certification.view', 'certifications.certification.create', 'certifications.certification.delete', 'certifications.certification.edit', 'certifications.certificationDocument.create']);
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([]));
        $id = A::id('laser');
        $page = 'http://localhost/admin/certifications/'.$id;
        $this->api->respond('DELETE', '/api/v1/certifications/'.$id, 422, A::refusal('certificationInUse', 'A tool or an area still requires this certification. Remove it there first.'));

        $this->call('DELETE', '/admin/certifications/'.$id, ['etag' => self::TAG], [], [], InPlace::pressed('certificationDeleteRefusal', $page))->assertRedirect($page);
        $this->api->respond('GET', '/api/v1/certifications/'.$id, 200, self::certification('laser', 'Laser engraver'));
        $after = (string) $this->get($page, InPlace::read('certificationDeleteRefusal'))->assertOk()->getContent();

        $this->assertStringContainsString('A tool or an area still requires this certification. Remove it there first.', InPlace::part($after, 'certificationDeleteRefusal'));
        $this->assertSame(1, substr_count($after, 'A tool or an area still requires this certification.'), 'It is drawn beside Delete alone.');
    }

    public function test_a_revoke_saved_in_the_modal_over_the_certifications_page_redraws_its_holders_in_place(): void
    {
        $this->signInHolding(['certifications.certification.view', 'certifications.certificationHolding.view', 'certifications.certificationHolding.revoke']);
        $id = A::id('laser');
        $page = 'http://localhost/admin/certifications/'.$id;
        $holding = self::holding('adaLaser', 'ada', 'Ada Member', 'laser', 'Laser engraver', 'current');
        $revoked = ['state' => 'revoked', 'revocation' => ['revokedAt' => self::moment(), 'revokedBy' => null, 'reason' => 'Unsafe.']] + $holding;
        $this->api->respond('POST', '/api/v1/certificationHoldings/'.A::id('adaLaser').'/revoke', 200, $revoked);

        $this->call('PUT', '/admin/certificationHoldings/'.A::id('adaLaser').'/revocation', ['reason' => 'Unsafe.', 'fromCertification' => '1', 'etag' => self::TAG], [], [], InPlace::fromModal($page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $this->api->respond('GET', '/api/v1/certifications/'.$id, 200, self::certification('laser', 'Laser engraver'));
        $this->api->respond('GET', '/api/v1/certificationHoldings', 200, A::list([$revoked]));
        $after = $this->get($page, InPlace::read(ShowCertification::HOLDERS))->assertOk();

        $holders = InPlace::part((string) $after->getContent(), ShowCertification::HOLDERS);
        $this->assertStringContainsString('Reason: Unsafe.', $holders);
        $this->assertStringNotContainsString('data-testid="revokeHolding"', $holders);
        $after->assertDontSee('data-testid="done"', false);
    }

    public function test_grant_opens_its_search_in_a_modal_and_a_grant_saved_there_redraws_the_holders_in_place(): void
    {
        $this->signInHolding(['members.person.view', 'members.personPhoto.view', 'members.person.identify', 'members.personList.view', 'certifications.certification.view', 'certifications.certificationHolding.view', 'certifications.certificationHolding.create']);
        $id = A::id('laser');
        $page = 'http://localhost/admin/certifications/'.$id;
        $holding = self::holding('adaLaser', 'ada', 'Ada Member', 'laser', 'Laser engraver', 'current');
        $this->api->fallback('GET', '/api/v1/certifications/'.$id, 200, self::certification('laser', 'Laser engraver'));
        $this->api->respond('GET', '/api/v1/people', 200, A::list([A::person('ada', 'Ada Member')]));
        $this->api->respond('POST', '/api/v1/people/'.A::id('ada').'/certificationHoldings', 200, $holding);
        $this->api->respond('GET', '/api/v1/certificationHoldings', 200, A::list([$holding]));

        $search = $this->get('/admin/certifications/'.$id.'/holders/new?search=ada', InPlace::fromModal($page))->assertOk();
        $this->call('POST', '/admin/people/'.A::id('ada').'/certifications', ['certificationId' => $id, 'note' => 'Checked.', 'fromCertification' => '1', 'idempotencyKey' => str_repeat('g', 32)], [], [], InPlace::fromModal($page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $after = $this->get($page, InPlace::read(ShowCertification::HOLDERS))->assertOk();

        $search->assertSee('data-mh-modal-body data-mh-modal-stays', false)->assertSee('data-mh-modal data-mh-combobox-act data-mh-page data-testid="grantTo"', false);
        $this->assertStringContainsString('Ada Member', InPlace::part((string) $after->getContent(), ShowCertification::HOLDERS));
        $after->assertDontSee('data-testid="done"', false);
    }

    public function test_a_grant_and_a_revoke_saved_in_the_modal_over_a_persons_access_section_redraw_its_certifications_card_in_place(): void
    {
        $this->signInHolding(['members.person.view', 'members.personPhoto.view', 'certifications.certification.view', 'certifications.certificationHolding.view', 'certifications.certificationHolding.create', 'certifications.certificationHolding.revoke']);
        $personId = A::id('ada');
        $page = 'http://localhost/admin/people/'.$personId;
        $holding = self::holding('adaLaser', 'ada', 'Ada Member', 'laser', 'Laser engraver', 'current');
        $revoked = ['state' => 'revoked', 'revocation' => ['revokedAt' => self::moment(), 'revokedBy' => null, 'reason' => 'Unsafe.']] + $holding;
        $this->api->fallback('GET', '/api/v1/people/'.$personId, 200, A::person('ada', 'Ada Member'));
        $this->api->fallback('GET', '/api/v1/people/'.$personId.'/privatePhoto', 404, A::refusal('notFound', 'There is no private photo.'));
        $this->api->respond('POST', '/api/v1/people/'.$personId.'/certificationHoldings', 200, $holding);

        $this->call('POST', '/admin/people/'.$personId.'/certifications', ['certificationId' => A::id('laser'), 'note' => 'Checked.', 'idempotencyKey' => str_repeat('f', 32)], [], [], InPlace::fromModal($page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page.'#access');
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/people/'.$personId.'/certificationHoldings'));
        $this->api->respond('GET', '/api/v1/people/'.$personId.'/certificationHoldings', 200, A::list([$holding]));
        $this->api->respond('GET', '/api/v1/people/'.$personId.'/certificationHoldings', 200, A::list([$revoked]));
        $after = $this->get($page, InPlace::read('personCertifications'))->assertOk();

        $card = InPlace::part((string) $after->getContent(), 'personCertifications');
        $this->assertStringContainsString('Laser engraver', $card);
        $this->assertStringContainsString('data-mh-target="personCertifications personSummary personGettingStarted" data-testid="revokeCertification"', $card, 'Revoke names the card too.');
        $after->assertDontSee('data-testid="done"', false);

        $this->api->respond('POST', '/api/v1/certificationHoldings/'.A::id('adaLaser').'/revoke', 200, $revoked);
        $this->call('PUT', '/admin/certificationHoldings/'.A::id('adaLaser').'/revocation', ['reason' => 'Unsafe.', 'etag' => self::TAG], [], [], InPlace::fromModal($page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page.'#access');
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/certificationHoldings/'.A::id('adaLaser').'/revoke'));

        $this->assertStringNotContainsString('data-testid="revokeCertification"', InPlace::part((string) $this->get($page, InPlace::read('personCertifications'))->assertOk()->getContent(), 'personCertifications'));
    }

    public function test_add_and_remove_on_a_tools_requires_card_redraw_it_in_place_and_a_refused_remove_is_drawn_in_it(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.create', 'access.tool.delete', 'access.tool.edit', 'certifications.certification.view']);
        $id = A::id('laser');
        $page = 'http://localhost/admin/tools/'.$id;
        $none = ['certifications' => []] + PlaceScreensTest::tool('laser', 'Laser engraver');
        $fire = ['certifications' => [['certification' => ['id' => A::id('fire'), 'etag' => '"r1e3094d2aad3a1d8bb89ff52aa739287"', 'name' => 'Fire safety'], 'required' => true, 'area' => null]]] + PlaceScreensTest::tool('laser', 'Laser engraver');
        $this->api->respond('GET', '/api/v1/tools/'.$id, 200, $none);
        $this->api->respond('GET', '/api/v1/tools/'.$id, 200, $fire);
        $this->api->respond('PUT', '/api/v1/tools/'.$id.'/requirements', 200, $fire);
        $this->api->respond('PUT', '/api/v1/tools/'.$id.'/requirements', 200, $none);
        $this->api->respond('PUT', '/api/v1/tools/'.$id.'/requirements', 422, A::refusal('unknownReference', 'Someone changed this tool just now. Look again before you remove it.'));

        $this->call('POST', '/admin/tools/'.$id.'/requirements', ['certificationId' => A::id('fire'), 'etag' => self::TAG], [], [], InPlace::fromModal($page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $after = $this->get($page, InPlace::read('placeRequires'))->assertOk();

        $card = InPlace::part((string) $after->getContent(), 'placeRequires');
        $this->assertStringContainsString('Fire safety', $card);
        $this->assertMatchesRegularExpression('#action="'.preg_quote($page, '#').'/requirements/'.A::id('fire').'" data-mh-target="placeHead placeRequires"\s*>#', $card, 'Remove keeps its "are you sure", and names the card.');
        $after->assertDontSee('data-testid="done"', false);

        $this->api->respond('GET', '/api/v1/tools/'.$id, 200, $none);
        $this->call('DELETE', '/admin/tools/'.$id.'/requirements/'.A::id('fire'), ['etag' => self::TAG], [], [], InPlace::pressed('placeRequires', $page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $this->assertCount(2, $this->api->callsTo('PUT', '/api/v1/tools/'.$id.'/requirements'), 'Remove sends the list once, after the one Add.');
        $this->assertStringNotContainsString('Fire safety', InPlace::part((string) $this->get($page, InPlace::read('placeRequires'))->assertOk()->getContent(), 'placeRequires'));

        $this->api->respond('GET', '/api/v1/tools/'.$id, 200, $fire);
        $this->call('DELETE', '/admin/tools/'.$id.'/requirements/'.A::id('fire'), ['etag' => self::TAG], [], [], InPlace::pressed('placeRequires', $page))->assertRedirect($page);
        $refused = (string) $this->get($page, InPlace::read('placeRequires'))->assertOk()->getContent();

        $this->assertStringContainsString('Someone changed this tool just now.', InPlace::part($refused, 'placeRequires'));
        $this->assertSame(1, substr_count($refused, 'Someone changed this tool just now.'), 'It is drawn on the card alone.');
    }

    /**
     * Send a plain grant to Laser engraver that is refused for missing requirements, and draw the form again
     * with its warning, which offers Grant anyway; then forget what was scripted, so the test scripts the
     * next answers from the start.
     *
     * @param  string  $personId  The person's id.
     */
    private function drawTheWarning(string $personId): void
    {
        $this->api->respond('POST', '/api/v1/people/'.$personId.'/certificationHoldings', 422, self::requirementsNotMet());
        $this->scriptTheFormAgain($personId);
        $this->post('/admin/people/'.$personId.'/certifications', ['certificationId' => A::id('laser'), 'note' => 'Showed safe start-up.', 'idempotencyKey' => str_repeat('d', 32)]);
        $this->get('/admin/people/'.$personId.'/certifications/new')->assertOk()->assertSee('name="overrideUnmetRequirements"', false);
        $this->api->forgetResponses();
    }

    /**
     * Script the reads of the grant's form drawn again after its refusal: the person, the certifications,
     * and what Laser engraver requires of them, from the certification and an area: Shop rules, the lathe's
     * rules, which are met, and the area's ID check and card.
     *
     * @param  string  $personId  The person's id.
     * @param  bool  $shopRulesMet  Whether the person has signed the shop rules.
     * @param  bool  $areaMet  Whether the person has what the area asks.
     */
    private function scriptTheFormAgain(string $personId, bool $shopRulesMet = false, bool $areaMet = false): void
    {
        $this->api->respond('GET', '/api/v1/people/'.$personId, 200, A::person('ada', 'Ada Member'));
        $this->api->respond('GET', '/api/v1/certifications', 200, A::list([self::certification('laser', 'Laser engraver'), self::certification('lathe', 'Wood lathe')]));
        $laser = ['id' => A::id('laser'), 'etag' => '"r9fa68c70f924ee0d49e4c64c74d6a9d7"', 'name' => 'Laser engraver'];
        $fromLaser = ['type' => 'certification'] + $laser;
        $fromWood = ['type' => 'area', 'id' => A::id('wood'), 'etag' => '"ra968cefe7db981439808acf4d1e17b65"', 'name' => 'Wood shop'];
        $document = static fn (string $word, string $title): array => ['id' => A::id($word), 'etag' => '"r1b2c3d4e5f60718293a4b5c6d7e8f901"', 'title' => $title, 'description' => '', 'version' => 1, 'bodyFormat' => 'markdown', 'mustBeSigned' => true, 'linkUrl' => null];
        $row = static fn (string $type, ?array $doc, ?string $accepts, bool $met, array $from): array => ['etag' => '"r0a1b2c3d4e5f60718293a4b5c6d7e8f9"', 'certification' => $laser, 'certifications' => [$laser], 'type' => $type, 'document' => $doc, 'accepts' => $accepts, 'met' => $met, 'from' => $from];
        $this->api->respond('GET', '/api/v1/people/'.$personId.'/requirements', 200, ['person' => ['id' => $personId, 'etag' => '"r7a6afbb2be356b11be866bf8804c06cd"', 'name' => 'Ada Member'], 'certifications' => [$laser], 'items' => [
            $row('agreement', $document('rules', 'Shop rules'), null, $shopRulesMet, $fromLaser),
            $row('agreement', $document('latheRules', 'Lathe rules'), null, true, $fromLaser),
            $row('identityCheck', null, null, $areaMet, $fromWood),
            $row('credential', null, 'either', $areaMet, $fromWood),
        ]]);
    }

    /**
     * The API's refusal of a grant to a person who does not meet Laser engraver's requirements, naming them.
     *
     * @return array<string, mixed>
     */
    private static function requirementsNotMet(): array
    {
        $refusal = A::refusal('requirementsNotMet', 'You can\'t grant Laser engraver until this person has: Shop rules signed, an ID check.');
        // A refusal names the certification and the document with no version tag.
        $refusedCertification = A::id('laser');
        $refusedDocument = A::id('rules');
        $refusal['error']['certifications'] = [['id' => $refusedCertification, 'name' => 'Laser engraver', 'unmetRequirements' => [
            ['type' => 'agreement', 'document' => ['id' => $refusedDocument, 'title' => 'Shop rules', 'mustBeSigned' => true], 'accepts' => null],
            ['type' => 'identityCheck', 'document' => null, 'accepts' => null],
        ]]];

        return $refusal;
    }

    /**
     * An agreement a grant was made past, as a grant records it.
     *
     * @return array<string, mixed>
     */
    private static function unmetAgreement(): array
    {
        return ['type' => 'agreement', 'document' => ['id' => A::id('rules'), 'etag' => '"r1b2c3d4e5f60718293a4b5c6d7e8f901"', 'title' => 'Shop rules'], 'accepts' => null];
    }

    /**
     * A certification as the API answers it: of no area, never expiring.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @param  array<string, mixed>  $fields  Fields that differ.
     * @return array<string, mixed>
     */
    private static function certification(string $word, string $name, array $fields = []): array
    {
        return $fields + [
            'id' => A::id($word),
            'etag' => '"r5f753309a82514f533539bfaa73dbe5f"', 'name' => $name, 'description' => '', 'area' => null, 'validityDays' => null, 'validityAppliesFrom' => null,
            'renewalOpensDays' => 60, 'renewableDaysAfterExpiry' => 90, 'renewalMethods' => [], 'program' => null, 'refresherProgram' => null,
            'removesFromProgramChannel' => false, 'permissions' => [], 'permissionsWithin' => 'everywhere', 'documents' => [], 'requirements' => [], 'retiredAt' => null, 'createdAt' => self::moment(), 'updatedAt' => self::moment(),
        ];
    }

    /**
     * A holding as the API answers it, granted by hand by nobody named a year ago, its days counted from today.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $personWord  The word of the holder's id.
     * @param  string  $personName  The holder's name.
     * @param  string  $certificationWord  The word of the certification's id.
     * @param  string  $certificationName  The certification's name.
     * @param  string  $state  Where it stands.
     * @param  array<string, mixed>  $grant  Fields of its last grant that differ.
     * @param  ?array<string, mixed>  $revocation  Its revocation; null for none.
     * @param  ?array<string, mixed>  $refresher  Its refresher; null for none.
     * @return array<string, mixed>
     */
    private static function holding(string $word, string $personWord, string $personName, string $certificationWord, string $certificationName, string $state, array $grant = [], ?array $revocation = null, ?array $refresher = null): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"r5f753309a82514f533539bfaa73dbe5f"', 'person' => ['id' => A::id($personWord), 'etag' => '"r7a6afbb2be356b11be866bf8804c06cd"', 'name' => $personName], 'certification' => ['id' => A::id($certificationWord), 'etag' => '"r9fa68c70f924ee0d49e4c64c74d6a9d7"', 'name' => $certificationName],
            'state' => $state, 'validFrom' => self::day('-1 year'), 'validUntil' => self::day('+20 days'), 'renewableFrom' => self::day('-40 days'), 'renewableUntil' => self::day('+110 days'),
            'documents' => [], 'area' => null, 'lastGrant' => $grant + ['id' => A::id($word.'Grant'), 'etag' => '"rdbf954c6734fdfe876312203751f0c1d"', 'method' => 'hand', 'grantedBy' => null, 'note' => null, 'grantedAt' => self::moment(), 'periodStartsOn' => self::day('-1 year'), 'sourceSession' => null, 'unmetRequirements' => null],
            'refresher' => $refresher, 'revocation' => $revocation, 'neededBy' => [], 'createdAt' => self::moment(), 'updatedAt' => self::moment(),
        ];
    }

    /**
     * A day as the API writes one, some time from today by the test's clock.
     *
     * @param  string  $relative  How far from today, as PHP reads it (`+20 days`).
     */
    private static function day(string $relative): string
    {
        return CarbonImmutable::now('UTC')->modify($relative)->format('Y-m-d');
    }

    /**
     * The moment the test's answers carry, now as the clock reads it.
     */
    private static function moment(): string
    {
        return PlaceScreensTest::moment();
    }
}
