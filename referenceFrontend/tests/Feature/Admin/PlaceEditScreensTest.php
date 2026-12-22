<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Services\Admin\Reauthentications;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\SeveralCallSave;
use App\Support\Kit\NoPermission;
use App\Support\Kit\Repeater;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Route;
use Psr\Log\LoggerInterface;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\MemoryLogger;

/**
 * The saves of a tool's page and an area's, which is its form (docs/design.md ACC-29, ACC-16, AGE-4, PRM-13,
 * D317), with the client faked: the
 * group Age rules, a row for each band with the three settings, and an area's group Hours, its rows, under
 * the place's own fields; each drawn disabled with the kit's sentence and never sent for a person who may
 * not manage the place. Save sends the age rules, then the hours, then the place's own fields, each only
 * where its group changed from what was drawn (rows in another order are no change, a group posted without
 * what it was drawn with is not sent), each with the tag the call before answered; the age rules and the
 * hours each ask the reauthentication, and only where they changed, before anything saves. A later call
 * refused after an earlier one saved draws the form again from the place as it stands, with what was typed
 * in the refused group, the refusal beside its row and the line that the other changes were saved. A
 * refusal with nothing saved keeps the tag that was sent and the values as drawn, so a second press goes
 * with the first tag. The old forms and their routes are gone.
 */
final class PlaceEditScreensTest extends AdminScreenTestCase
{
    /** The version tag of the tool and the area as the API answers them. */
    private const string TAG = '"rd36b7b3110816836da70cca8c8386b79"';

    /** The version tag after the first call saved. */
    private const string TAG_ONE = '"r1111111111111111111111111111aaaa"';

    /** The version tag after the second call saved. */
    private const string TAG_TWO = '"r2222222222222222222222222222bbbb"';

    /** The version tag after someone else changed the place. */
    private const string NEWER = '"r0000000000000000000000000000beef"';

    public function test_a_tools_edit_draws_age_rules_with_each_band_its_three_settings_and_the_card_has_no_press(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.create', 'access.tool.delete', 'access.tool.edit', 'access.area.view']);
        $wood = ['id' => A::id('wood'), 'etag' => '"r350b2c0d4deeb08ae6ca12a5fc98299c"', 'name' => 'Wood shop'];
        $this->scriptTool(self::lines(['notAtAll', 'withGuardian', 'alone'], [$wood, null, null], ['alone', 'withGuardian', 'alone']));

        $form = $this->get('/admin/tools/'.self::saw());

        self::assertAdminPage($form);
        $form->assertSeeInOrder(['Track saw', 'Save', 'Details', 'Name', 'Session', 'Time limit', 'Access', 'Age rules',
            'Under 16', 'Alone: let in by themselves', 'With a guardian: let in only while their guardian is present', 'Not at all: shut out',
            'Wood shop</a>', 'sets “Shut out” for this age, which holds here whatever is chosen.',
            '16 to 17', '18 and over'], false);
        $html = (string) $form->getContent();
        $group = self::element($html, 'fieldset[data-testid="placeAgeLinesGroup"]');
        $this->assertFalse($group->hasAttribute('disabled'));
        $this->assertMatchesRegularExpression('#name="ageLines\[0\]\[line\]" value="alone" checked#', $html, 'A row starts from the place\'s own line, never the line in force.');
        $this->assertMatchesRegularExpression('#name="ageLines\[16\]\[line\]" value="withGuardian" checked#', $html, 'A row is named by the age its band starts at.');
        $this->assertSame('0:alone 16:withGuardian 18:alone', self::fieldsOf($html)['drawnAgeLines']);
        $this->assertStringNotContainsString('placeHoursGroup', $html, 'A tool has no hours.');
        $this->assertStringNotContainsString('mh-modal-page', $html, 'The page is the form, and no modal.');
        $form->assertDontSee('Edit age rules')->assertDontSee('/ageLines', false);
    }

    public function test_an_areas_edit_draws_age_rules_then_hours_each_saying_it_holds_inside_and_the_cards_have_no_press(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit']);
        $this->scriptArea(self::lines(['alone', 'alone', 'alone']) + self::hours([self::period('saturday', '08:00', '22:00')]));

        $form = $this->get('/admin/areas/'.self::wood());

        self::assertAdminPage($form);
        $form->assertSeeInOrder(['Wood shop', 'Save', 'Details', 'Name', 'Inside', 'Address', 'Access', 'Each holds for every tool and area inside Wood shop.', 'Age rules', 'Under 16',
            'Hours', 'Use 24-hour time', 'Day', 'Remove', '+ Add hours']);
        $html = (string) $form->getContent();
        $this->assertStringContainsString('name="hours[0][opens]" value="08:00"', $html);
        $this->assertStringNotContainsString('name="hours[1][opens]"', $html, 'No empty row where the area has hours.');
        $this->assertSame('saturday 08:00 22:00', self::fieldsOf($html)['drawnHours']);
        $this->assertFalse(self::element($html, 'fieldset[data-testid="placeHoursGroup"]')->hasAttribute('disabled'));

        $this->assertStringNotContainsString('Edit hours', $html);
        $this->assertStringNotContainsString('Edit age rules', $html);
        $this->assertStringContainsString('data-mh-target="placeHead placeBody"', $html, 'Save redraws the head and the body, the form among it.');
    }

    public function test_the_old_forms_and_their_routes_are_gone(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit', 'access.tool.view', 'access.tool.create', 'access.tool.delete', 'access.tool.edit']);

        foreach (['admin.areas.hours.edit', 'admin.areas.hours.set', 'admin.areas.ageLines.edit', 'admin.areas.ageLines.set', 'admin.tools.ageLines.edit', 'admin.tools.ageLines.set'] as $route) {
            $this->assertFalse(Route::has($route), $route.' is gone.');
        }
        foreach (['/admin/areas/'.self::wood().'/hours/edit', '/admin/tools/'.self::saw().'/ageLines/edit', '/admin/areas/'.self::wood().'/ageLines/edit'] as $form) {
            $this->assertContains($this->get($form)->getStatusCode(), [404, 405], $form.' draws nothing.');
        }
        $this->assertContains($this->put('/admin/areas/'.self::wood().'/hours', ['etag' => self::TAG])->getStatusCode(), [404, 405]);
        $this->assertContains($this->put('/admin/tools/'.self::saw().'/ageLines', ['etag' => self::TAG])->getStatusCode(), [404, 405]);
        $this->assertSame([], $this->changes());
    }

    public function test_without_the_permission_to_manage_every_group_and_save_are_drawn_disabled_and_what_is_posted_is_never_sent(): void
    {
        $this->signInHolding(['access.area.view']);
        $this->scriptArea(self::lines(['alone', 'alone', 'alone']) + self::hours([self::period('monday', '09:00', '17:00')]));

        $page = $this->get('/admin/areas/'.self::wood())->assertOk();
        $html = (string) $page->getContent();

        foreach (['placeOwnFields', 'placeAgeLinesGroup', 'placeHoursGroup'] as $testid) {
            $group = self::element($html, 'fieldset[data-testid="'.$testid.'"]');
            $this->assertTrue($group->hasAttribute('disabled'), $testid.' is drawn disabled, never left out.');
            $this->assertStringContainsString(NoPermission::WORDS, (string) $group->textContent);
        }
        self::assertControlDisabled($page, 'save');
        $this->assertStringNotContainsString('may ask you to confirm it is you', $html, 'The line about the dialog is drawn only where the person may change what asks it.');
        $form = self::fieldsOf($html);
        $this->assertArrayNotHasKey('name', $form, 'The browser sends nothing of a disabled group.');
        $this->assertArrayNotHasKey('drawnAgeLines', $form);
        $this->assertArrayNotHasKey('drawnHours', $form);
        $this->assertArrayNotHasKey('hours', $form);

        $this->patch('/admin/areas/'.self::wood(), [...$form, 'name' => 'Renamed', 'areaId' => '', 'drawnAgeLines' => '0:alone 16:alone 18:alone', 'ageLines' => self::chosen(['notAtAll', 'alone', 'alone']),
            'drawnHours' => 'monday 09:00 17:00', 'hours' => [0 => self::period('monday', '00:00', '24:00')]])->assertSessionHas('admin.refusal.message', NoPermission::WORDS);

        $this->assertSame([], $this->changes(), 'Nothing posted by hand goes, and the press is answered as the disabled Save.');
    }

    public function test_a_form_sent_as_it_was_drawn_calls_nothing_and_rows_in_another_order_are_no_change(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit']);
        $this->scriptArea(self::lines(['alone', 'withGuardian', 'alone']) + self::hours([self::period('monday', '09:00', '17:00'), self::period('friday', '18:00', '24:00')]));
        $form = self::fieldsOf((string) $this->get('/admin/areas/'.self::wood())->assertOk()->getContent());

        $this->patch('/admin/areas/'.self::wood(), $form)->assertRedirect('/admin/areas/'.self::wood());
        $this->patch('/admin/areas/'.self::wood(), [...$form, 'hours' => [0 => self::period('friday', '18:00', '24:00'), 1 => self::period('monday', '09:00', '17:00'), 2 => self::period('monday', '', '')]])
            ->assertRedirect('/admin/areas/'.self::wood());

        $this->assertSame([], $this->changes(), 'Nothing changed, so nothing is sent, and no dialog is asked.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/frontendReauthentications'));
        $this->get('/admin/areas')->assertSee('Nothing changed');
    }

    public function test_a_group_posted_without_what_it_was_drawn_with_is_not_sent_never_read_as_cleared(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit']);
        $this->scriptArea(self::lines(['notAtAll', 'alone', 'alone']) + self::hours([self::period('monday', '09:00', '17:00')]));
        $this->api->respond('PATCH', '/api/v1/areas/'.self::wood(), 200, ['etag' => self::TAG_ONE] + self::area());
        $form = self::fieldsOf((string) $this->get('/admin/areas/'.self::wood())->assertOk()->getContent());
        unset($form['drawnHours'], $form['hours'], $form['drawnAgeLines'], $form['ageLines']);

        $this->patch('/admin/areas/'.self::wood(), [...$form, 'name' => 'Renamed'])->assertRedirect('/admin/areas/'.self::wood());

        $this->assertSame(['PATCH /api/v1/areas/'.self::wood()], $this->changes(), 'No hours and no lines are sent: every hour and every age alone are never set by a missing group.');
        $this->assertSame(['name' => 'Renamed', 'address' => null], $this->api->callsTo('PATCH', '/api/v1/areas/'.self::wood())[0]['body']);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/frontendReauthentications'), 'The name alone asks no dialog.');
    }

    public function test_hours_changed_alone_ask_the_reauthentication_before_anything_saves_and_are_sent_whole_with_the_tag_drawn(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit']);
        // The area asks an ID check of its own, so the form carries its requirements as the browser sends them.
        $this->scriptArea(self::lines(['alone', 'alone', 'alone']) + self::hours([]), ['requirements' => [['type' => 'identityCheck', 'document' => null, 'from' => null]]]);
        $form = self::fieldsOf((string) $this->get('/admin/areas/'.self::wood())->assertOk()->getContent());
        $input = [...$form, 'hours' => [0 => self::period('monday', '09:00', '21:00'), 1 => self::period('monday', '', '')]];

        $this->sendThroughReauthentication('PUT', '/api/v1/areas/'.self::wood().'/hours', 200, ['etag' => self::TAG_ONE] + self::area() + self::hours([self::period('monday', '09:00', '21:00')]),
            '/admin/areas/'.self::wood(), 'PATCH', '/admin/areas/'.self::wood(), $input, 'setAreaHours', ['areaId' => self::wood()])
            ->assertRedirect('/admin/areas/'.self::wood());

        $this->assertSame(['PUT /api/v1/areas/'.self::wood().'/hours', 'PUT /api/v1/areas/'.self::wood().'/hours'], $this->changes(), 'Nothing else is sent: not before the dialog, and not the fields left as drawn.');
        $this->assertSame(['hours' => [self::period('monday', '09:00', '21:00')]], $this->api->callsTo('PUT', '/api/v1/areas/'.self::wood().'/hours')[1]['body'], 'A blank row is not sent.');
        $this->assertSame([self::TAG, self::TAG], $this->tags(), 'The form kept through the dialog sends the tag it was drawn with.');
    }

    public function test_age_rules_ask_the_reauthentication_first_and_the_name_goes_after_with_the_tag_they_answered(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.create', 'access.tool.delete', 'access.tool.edit', 'access.area.view']);
        $this->scriptTool(self::lines(['alone', 'withGuardian', 'alone']));
        $form = self::fieldsOf((string) $this->get('/admin/tools/'.self::saw())->assertOk()->getContent());
        $this->api->respond('PATCH', '/api/v1/tools/'.self::saw(), 200, ['etag' => self::TAG_TWO] + PlaceScreensTest::tool('saw', 'Panel saw'));

        $this->sendThroughReauthentication('PUT', '/api/v1/tools/'.self::saw().'/ageLines', 200, ['etag' => self::TAG_ONE] + PlaceScreensTest::tool('saw', 'Track saw') + self::lines(['notAtAll', 'withGuardian', 'alone']),
            '/admin/tools/'.self::saw(), 'PATCH', '/admin/tools/'.self::saw(), [...$form, 'name' => 'Panel saw', 'ageLines' => self::chosen(['notAtAll', 'withGuardian', 'alone'])],
            'setToolAgeLines', ['toolId' => self::saw()])
            ->assertRedirect('/admin/tools/'.self::saw());

        $this->assertSame(['PUT /api/v1/tools/'.self::saw().'/ageLines', 'PUT /api/v1/tools/'.self::saw().'/ageLines', 'PATCH /api/v1/tools/'.self::saw()], $this->changes(),
            'The name is not saved before the dialog, and goes once, after it.');
        $this->assertSame(['ageLines' => [['fromAge' => 0, 'line' => 'notAtAll'], ['fromAge' => 16, 'line' => 'withGuardian'], ['fromAge' => 18, 'line' => 'alone']]],
            $this->api->callsTo('PUT', '/api/v1/tools/'.self::saw().'/ageLines')[1]['body']);
        $this->assertSame([self::TAG, self::TAG, self::TAG_ONE], $this->tags());
        $this->assertSame(['name' => 'Panel saw', 'areaId' => null, 'sessionMode' => 'onAndOff', 'sessionSeconds' => 14400], $this->api->callsTo('PATCH', '/api/v1/tools/'.self::saw())[0]['body']);
    }

    public function test_a_save_of_every_group_goes_age_rules_then_hours_then_the_area_each_with_the_tag_the_call_before_answered_and_redraws_the_page_in_place(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit']);
        $this->scriptArea(self::lines(['alone', 'alone', 'alone']) + self::hours([]));
        $form = self::fieldsOf((string) $this->get('/admin/areas/'.self::wood())->assertOk()->getContent());
        $saved = ['etag' => self::TAG_TWO] + self::area('Woodworking') + self::lines(['notAtAll', 'alone', 'alone']) + self::hours([self::period('sunday', '12:00', '18:00')]);
        $this->api->respond('PUT', '/api/v1/areas/'.self::wood().'/ageLines', 200, ['etag' => self::TAG_ONE] + self::area());
        $this->api->respond('PUT', '/api/v1/areas/'.self::wood().'/hours', 200, ['etag' => self::TAG_TWO] + self::area());
        $this->api->respond('PATCH', '/api/v1/areas/'.self::wood(), 200, $saved);
        $page = 'http://localhost/admin/areas/'.self::wood();

        $this->patch('/admin/areas/'.self::wood(), [...$form, 'name' => 'Woodworking', 'ageLines' => self::chosen(['notAtAll', 'alone', 'alone']), 'hours' => [0 => self::period('sunday', '12:00', '18:00')]])
            ->assertRedirect($page);

        $this->assertSame(['PUT /api/v1/areas/'.self::wood().'/ageLines', 'PUT /api/v1/areas/'.self::wood().'/hours', 'PATCH /api/v1/areas/'.self::wood()], $this->changes());
        $this->assertSame([self::TAG, self::TAG_ONE, self::TAG_TWO], $this->tags());
        $this->api->fallback('GET', '/api/v1/areas/'.self::wood(), 200, $saved);
        $redrawn = $this->get($page, InPlace::read('placeHead placeBody'))->assertOk();
        $html = (string) $redrawn->getContent();
        $this->assertStringContainsString('name="hours[0][opens]" value="12:00"', InPlace::part($html, 'placeBody'));
        $this->assertMatchesRegularExpression('#name="ageLines\[0\]\[line\]" value="notAtAll" checked#', InPlace::part($html, 'placeBody'));
        $redrawn->assertSee('data-mh-notice data-testid="done">Area saved</div>', false);
    }

    public function test_a_save_of_all_four_groups_goes_age_rules_hours_requirements_then_the_area_each_with_the_tag_the_call_before_answered(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit']);
        $own = ['certification' => ['id' => A::id('saw'), 'etag' => '"red454e0a4057fae18ccb8bb06cca4564"', 'name' => 'Track saw'], 'required' => false, 'area' => null];
        $this->scriptArea(self::lines(['alone', 'alone', 'alone']) + self::hours([]) + ['requirements' => [], 'certifications' => [$own]]);
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([]));
        $form = self::fieldsOf((string) $this->get('/admin/areas/'.self::wood())->assertOk()->getContent());
        $this->api->respond('PUT', '/api/v1/areas/'.self::wood().'/ageLines', 200, ['etag' => self::TAG_ONE] + self::area());
        $this->api->respond('PUT', '/api/v1/areas/'.self::wood().'/hours', 200, ['etag' => self::TAG_TWO] + self::area());
        $this->api->respond('PUT', '/api/v1/areas/'.self::wood().'/requirements', 200, ['etag' => self::NEWER] + self::area());
        $this->api->respond('PATCH', '/api/v1/areas/'.self::wood(), 200, self::area('Woodworking'));

        $this->patch('/admin/areas/'.self::wood(), [...$form, 'name' => 'Woodworking', 'ageLines' => self::chosen(['notAtAll', 'alone', 'alone']), 'hours' => [0 => self::period('sunday', '12:00', '18:00')],
            'requirements' => [0 => ['type' => 'identityCheck', 'documentId' => '']]])->assertRedirect('/admin/areas/'.self::wood());

        $id = self::wood();
        $this->assertSame(['PUT /api/v1/areas/'.$id.'/ageLines', 'PUT /api/v1/areas/'.$id.'/hours', 'PUT /api/v1/areas/'.$id.'/requirements', 'PATCH /api/v1/areas/'.$id], $this->changes());
        $this->assertSame([self::TAG, self::TAG_ONE, self::TAG_TWO, self::NEWER], $this->tags());
        $this->assertSame(['certifications' => [['certificationId' => A::id('saw'), 'required' => false]], 'requirements' => [['type' => 'identityCheck']]],
            $this->api->callsTo('PUT', '/api/v1/areas/'.$id.'/requirements')[0]['body'], 'The area\'s own certifications go with the rows, so none is dropped.');
    }

    public function test_requirements_refused_after_the_hours_saved_say_so_keep_the_rows_typed_and_draw_the_fault_on_its_row(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit']);
        $this->api->respond('GET', '/api/v1/areas/'.self::wood(), 200, self::area() + self::lines(['alone', 'alone', 'alone']) + self::hours([]) + ['etag' => '"r444acec1a3a57f4bfd95d86ae9535b26"', 'requirements' => [], 'certifications' => []]);
        $this->api->respond('GET', '/api/v1/areas/'.self::wood(), 200, self::area() + self::lines(['alone', 'alone', 'alone']) + self::hours([]) + ['etag' => '"r444acec1a3a57f4bfd95d86ae9535b26"', 'requirements' => [], 'certifications' => []]);
        $this->api->respond('GET', '/api/v1/areas/'.self::wood(), 200, ['etag' => self::TAG_ONE] + self::area() + self::lines(['alone', 'alone', 'alone']) + self::hours([self::period('sunday', '12:00', '18:00')]) + ['etag' => '"r444acec1a3a57f4bfd95d86ae9535b26"', 'requirements' => [], 'certifications' => []]);
        $this->api->fallback('GET', '/api/v1/areas', 200, A::list([self::area()]));
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([A::agreement('lift', 1, ['title' => 'Lifting rules'])]));
        $form = self::fieldsOf((string) $this->get('/admin/areas/'.self::wood())->assertOk()->getContent());
        $this->api->respond('PUT', '/api/v1/areas/'.self::wood().'/hours', 200, ['etag' => self::TAG_ONE] + self::area());
        $this->api->respond('PUT', '/api/v1/areas/'.self::wood().'/requirements', 400, A::refusal('invalidArgument', 'Some of what you entered is not right.', ['requirements.1.documentId' => 'Each agreement is named once.']));

        $this->patch('/admin/areas/'.self::wood(), [...$form, 'hours' => [0 => self::period('sunday', '12:00', '18:00')],
            'requirements' => [0 => ['type' => 'agreement', 'documentId' => A::id('lift')], 4 => ['type' => 'agreement', 'documentId' => A::id('lift')]]])->assertRedirect('/admin/areas/'.self::wood());

        $this->assertSame(['PUT /api/v1/areas/'.self::wood().'/hours', 'PUT /api/v1/areas/'.self::wood().'/requirements'], $this->changes());
        $html = (string) $this->get('/admin/areas/'.self::wood())->assertOk()->getContent();
        $this->assertStringContainsString('data-testid="othersSaved">'.SeveralCallSave::OTHERS_SAVED, $html);
        $this->assertMatchesRegularExpression('#name="requirements\[1\]\[documentId\]".*?Each agreement is named once\.#s', $html, 'The fault is drawn on the row as sent.');
        $fields = self::fieldsOf($html);
        $this->assertSame(self::TAG_ONE, $fields['etag'], 'The tag is the area\'s as it now stands.');
        $this->assertSame('sunday 12:00 18:00', $fields['drawnHours'], 'The saved hours are drawn as the area holds them, so they are not sent again.');
        $this->assertCount(2, $fields['requirements'], 'The rows typed are kept.');
    }

    public function test_hours_refused_after_the_age_rules_saved_draw_the_form_from_the_area_as_it_stands_with_the_hours_typed_and_the_refusal_beside_its_row(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit']);
        $this->api->respond('GET', '/api/v1/areas/'.self::wood(), 200, self::area() + self::lines(['alone', 'alone', 'alone']) + self::hours([]));
        $this->api->respond('GET', '/api/v1/areas/'.self::wood(), 200, ['etag' => self::TAG_ONE] + self::area() + self::lines(['notAtAll', 'alone', 'alone']) + self::hours([]));
        $this->api->fallback('GET', '/api/v1/areas', 200, A::list([self::area()]));
        $form = self::fieldsOf((string) $this->get('/admin/areas/'.self::wood())->assertOk()->getContent());
        $this->api->respond('PUT', '/api/v1/areas/'.self::wood().'/ageLines', 200, ['etag' => self::TAG_ONE] + self::area());
        $this->api->respond('PUT', '/api/v1/areas/'.self::wood().'/hours', 400, A::refusal('invalidArgument', 'A period has to close after it opens.', ['hours.1.closes' => 'Give a time after it opens.']));

        $this->patch('/admin/areas/'.self::wood(), [...$form, 'name' => 'Renamed', 'ageLines' => self::chosen(['notAtAll', 'alone', 'alone']),
            'hours' => [0 => self::period('monday', '09:00', '17:00'), 1 => self::period('tuesday', '', ''), 2 => self::period('friday', '09:00', '07:00')]])
            ->assertRedirect('/admin/areas/'.self::wood());

        $this->assertSame(['PUT /api/v1/areas/'.self::wood().'/ageLines', 'PUT /api/v1/areas/'.self::wood().'/hours'], $this->changes(), 'The name, still to come, is not sent.');
        $html = (string) $this->get('/admin/areas/'.self::wood())->assertOk()->getContent();
        $this->assertInOrder($html, ['A period has to close after it opens.', 'data-testid="othersSaved">'.SeveralCallSave::SOME_SAVED, 'Name']);
        $this->assertStringContainsString('name="hours[2][closes]" value="07:00"', $html, 'What was typed in the refused group is kept.');
        $this->assertMatchesRegularExpression('#name="hours\[2\]\[closes\]" value="07:00".*?data-testid="hoursRowFault">Give a time after it opens.</div>#s', $html, 'The refusal is drawn beside the row it came from, the third on the form.');
        $this->assertStringContainsString('value="Renamed"', $html, 'The name still to come is kept as typed.');
        $fields = self::fieldsOf($html);
        $this->assertSame(self::TAG_ONE, $fields['etag'], 'The tag is the area\'s as it now stands.');
        $this->assertSame('0:notAtAll 16:alone 18:alone', $fields['drawnAgeLines'], 'What it was drawn with is the area\'s as it now stands, so the saved lines are not sent again.');
    }

    public function test_after_a_refusal_the_frontend_made_a_second_press_over_lines_changed_meanwhile_goes_with_the_first_tag(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.create', 'access.tool.delete', 'access.tool.edit', 'access.area.view']);
        $this->api->respond('GET', '/api/v1/tools/'.self::saw(), 200, PlaceScreensTest::tool('saw', 'Track saw') + self::lines(['alone', 'alone', 'alone']));
        $this->api->respond('GET', '/api/v1/tools/'.self::saw(), 200, ['etag' => self::NEWER] + PlaceScreensTest::tool('saw', 'Track saw') + self::lines(['notAtAll', 'notAtAll', 'alone']));
        $this->api->fallback('GET', '/api/v1/areas', 200, A::list([self::area()]));
        $this->api->respond('PATCH', '/api/v1/tools/'.self::saw(), 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $form = self::fieldsOf((string) $this->get('/admin/tools/'.self::saw())->assertOk()->getContent());

        $this->patch('/admin/tools/'.self::saw(), [...$form, 'sessionMinutes' => 'ten'])->assertRedirect('/admin/tools/'.self::saw());
        $this->assertSame([], $this->changes(), 'The frontend refuses the time limit before sending anything.');
        $again = self::fieldsOf((string) $this->get('/admin/tools/'.self::saw())->assertOk()->getContent());
        $this->assertSame(self::TAG, $again['etag'], 'The form goes on carrying the tag it was sent with.');
        $this->assertSame('0:alone 16:alone 18:alone', $again['drawnAgeLines'], 'And the lines it was drawn with, so the untouched group is not read as a change.');
        $this->patch('/admin/tools/'.self::saw(), [...$again, 'sessionMinutes' => '60'])->assertRedirect('/admin/tools/'.self::saw());

        $this->assertSame(['PATCH /api/v1/tools/'.self::saw()], $this->changes(), 'The lines left as drawn are not sent over the change made meanwhile.');
        $this->assertSame([self::TAG], $this->tags(), 'The second press goes with the first tag, so the server refuses it.');
    }

    public function test_a_save_over_another_change_is_drawn_again_with_the_hours_typed_the_tag_sent_and_the_hours_as_they_now_stand(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit']);
        $this->api->respond('GET', '/api/v1/areas/'.self::wood(), 200, self::area() + self::lines(['alone', 'alone', 'alone']) + self::hours([]));
        $this->api->respond('GET', '/api/v1/areas/'.self::wood(), 200, ['etag' => self::NEWER] + self::area() + self::lines(['notAtAll', 'alone', 'alone']) + self::hours([self::period('tuesday', '10:00', '12:00')]));
        $this->api->fallback('GET', '/api/v1/areas', 200, A::list([self::area()]));
        $this->api->respond('PUT', '/api/v1/areas/'.self::wood().'/hours', 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $form = self::fieldsOf((string) $this->get('/admin/areas/'.self::wood())->assertOk()->getContent());

        $this->patch('/admin/areas/'.self::wood(), [...$form, 'hours' => [0 => self::period('monday', '07:00', '09:00')]])->assertRedirect('/admin/areas/'.self::wood());

        $again = $this->get('/admin/areas/'.self::wood())->assertOk();
        $again->assertSeeInOrder(['Someone changed this since you opened it. Open it again and make your change there.', 'Current age rules: Under 16: Shut out; 16 to 17: Let in by themselves; 18 and over: Let in by themselves.', 'Current hours: Tuesday 10:00 am – 12:00 pm.', 'Day']);
        $again->assertSee('name="hours[0][opens]" value="07:00"', false)->assertDontSee(SeveralCallSave::OTHERS_SAVED);
        $fields = self::fieldsOf((string) $again->getContent());
        $this->assertSame(self::TAG, $fields['etag']);
        $this->assertSame('', $fields['drawnHours'], 'Every hour, as first drawn, comes back with the form.');
    }

    public function test_a_refused_band_is_drawn_beside_its_row_in_the_servers_words_with_what_was_chosen_kept_on_its_own_band(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit']);
        $this->scriptArea(self::lines(['alone', 'alone', 'alone']) + self::hours([]));
        $this->api->respond('PUT', '/api/v1/areas/'.self::wood().'/ageLines', 422, A::refusal('ageBandUnknown', 'The age groups changed. Look again before you save.', ['ageLines.1.fromAge' => 'No age group starts at 16 now.']));
        $form = self::fieldsOf((string) $this->get('/admin/areas/'.self::wood())->assertOk()->getContent());

        $this->patch('/admin/areas/'.self::wood(), [...$form, 'ageLines' => self::chosen(['alone', 'notAtAll', 'alone'])])->assertRedirect('/admin/areas/'.self::wood());

        $html = (string) $this->get('/admin/areas/'.self::wood())->assertOk()->getContent();
        $this->assertInOrder($html, ['data-testid="refusal"', 'The age groups changed. Look again before you save.', 'Under 16']);
        $this->assertMatchesRegularExpression('#name="ageLines\[16\]\[line\]" value="notAtAll" checked.*?<div class="invalid-feedback d-block" data-testid="ageLineFault">No age group starts at 16 now.</div>\s*</div>\s*<div class="mb-3" data-testid="ageLineRow">\s*<div class="form-label" aria-hidden="true">18 and over#s', $html, 'It is drawn beside its own row, which keeps what was chosen.');
        $this->assertSame(1, substr_count($html, 'data-testid="ageLineFault"'));
    }

    public function test_after_a_refusal_a_choice_is_put_back_only_on_the_band_it_was_chosen_for(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.create', 'access.tool.delete', 'access.tool.edit', 'access.area.view']);
        $this->api->respond('GET', '/api/v1/tools/'.self::saw(), 200, PlaceScreensTest::tool('saw', 'Track saw') + self::lines(['alone', 'alone', 'alone']));
        $this->api->respond('GET', '/api/v1/tools/'.self::saw(), 200, PlaceScreensTest::tool('saw', 'Track saw') + ['etag' => '"rc4c0b096378f066ce76602f4f5416a36"', 'ageLines' => [
            ['fromAge' => 0, 'untilAge' => 14, 'line' => 'alone', 'lineInForce' => 'alone', 'lineInForceFrom' => null],
            ['fromAge' => 14, 'untilAge' => 18, 'line' => 'alone', 'lineInForce' => 'alone', 'lineInForceFrom' => null],
            ['fromAge' => 18, 'untilAge' => null, 'line' => 'alone', 'lineInForce' => 'alone', 'lineInForceFrom' => null],
        ]]);
        $this->api->fallback('GET', '/api/v1/areas', 200, A::list([self::area()]));
        $this->api->respond('PUT', '/api/v1/tools/'.self::saw().'/ageLines', 422, A::refusal('ageBandUnknown', 'The age groups changed. Look again before you save.', ['ageLines.1.fromAge' => 'No age group starts at 16 now.']));
        $form = self::fieldsOf((string) $this->get('/admin/tools/'.self::saw())->assertOk()->getContent());

        $this->patch('/admin/tools/'.self::saw(), [...$form, 'ageLines' => self::chosen(['alone', 'notAtAll', 'alone'])])->assertRedirect('/admin/tools/'.self::saw());

        $html = (string) $this->get('/admin/tools/'.self::saw())->assertOk()->assertSeeInOrder(['Under 14', '14 to 17', '18 and over'])->getContent();
        $this->assertMatchesRegularExpression('#name="ageLines\[14\]\[line\]" value="alone" checked#', $html, 'The choice made for 16 to 17 does not land on 14 to 17.');
        $this->assertStringNotContainsString('value="notAtAll" checked', $html);
    }

    public function test_a_form_drawn_with_no_tag_sends_the_empty_one_and_the_save_goes_through(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.create', 'access.tool.delete', 'access.tool.edit', 'access.area.view']);
        $this->scriptTool(self::lines(['alone', 'alone', 'alone']));
        $this->api->respond('PUT', '/api/v1/tools/'.self::saw().'/ageLines', 200, PlaceScreensTest::tool('saw', 'Track saw') + self::lines(['notAtAll', 'alone', 'alone']));
        $form = self::fieldsOf((string) $this->get('/admin/tools/'.self::saw())->assertOk()->getContent());

        $this->patch('/admin/tools/'.self::saw(), [...$form, 'etag' => '', 'ageLines' => self::chosen(['notAtAll', 'alone', 'alone'])])->assertRedirect('/admin/tools/'.self::saw());

        $this->assertSame([''], $this->tags(), 'The frontend refuses nothing for lack of a tag: the server decides.');
    }

    public function test_a_band_sent_with_no_line_of_the_three_sends_nothing_and_is_marked_on_its_row(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.create', 'access.tool.delete', 'access.tool.edit', 'access.area.view']);
        $this->scriptTool(self::lines(['alone', 'alone', 'alone']));
        $form = self::fieldsOf((string) $this->get('/admin/tools/'.self::saw())->assertOk()->getContent());

        $this->patch('/admin/tools/'.self::saw(), [...$form, 'name' => 'Panel saw', 'ageLines' => [0 => ['line' => 'notAtAll'], 16 => ['line' => 'sometimes'], 18 => ['line' => 'alone']]])
            ->assertRedirect('/admin/tools/'.self::saw());

        $this->assertSame([], $this->changes());
        $html = (string) $this->get('/admin/tools/'.self::saw())->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#data-testid="ageLineFault">Choose one of the three.</div>#', $html);
        $this->assertMatchesRegularExpression('#name="ageLines\[0\]\[line\]" value="notAtAll" checked#', $html, 'What was chosen is put back.');
    }

    public function test_with_script_off_add_hours_saves_nothing_and_draws_the_rows_typed_and_one_more(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit']);
        $this->scriptArea(self::lines(['alone', 'alone', 'alone']) + self::hours([]));
        $form = self::fieldsOf((string) $this->get('/admin/areas/'.self::wood())->assertOk()->getContent());

        $this->patch('/admin/areas/'.self::wood(), [...$form, 'hours' => [0 => self::period('friday', '18:00', '22:00')], Repeater::FIELD => 'add hours'])
            ->assertRedirect('/admin/areas/'.self::wood());

        $this->assertSame([], $this->changes(), 'Add saves nothing.');
        $html = (string) $this->get('/admin/areas/'.self::wood())->assertOk()->getContent();
        $this->assertStringContainsString('name="hours[0][opens]" value="18:00"', $html);
        $this->assertStringContainsString('name="hours[1][opens]" value=""', $html);
        $this->assertSame('', self::fieldsOf($html)['drawnHours'], 'The hours it was drawn with come back with the rows.');
    }

    public function test_a_form_sent_without_its_tag_sends_nothing_and_is_drawn_as_the_server_would_with_the_fault_logged(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->signInHolding(['access.tool.view', 'access.tool.create', 'access.tool.delete', 'access.tool.edit', 'access.area.view']);
        $this->scriptTool(self::lines(['alone', 'alone', 'alone']));
        $form = self::fieldsOf((string) $this->get('/admin/tools/'.self::saw())->assertOk()->getContent());
        unset($form['etag']);

        $this->patch('/admin/tools/'.self::saw(), [...$form, 'ageLines' => self::chosen(['notAtAll', 'alone', 'alone'])])->assertRedirect('/admin/tools/'.self::saw());

        $this->assertSame([], $this->changes());
        $this->assertTrue($log->has('error', RefusalsForPeople::UNTAGGED));
        $html = (string) $this->get('/admin/tools/'.self::saw())->assertSeeInOrder(['data-testid="refusal"', 'Open it first, then save.'], false)->getContent();
        $this->assertMatchesRegularExpression('#name="ageLines\[0\]\[line\]" value="notAtAll" checked#', $html, 'What was chosen is put back.');
    }

    public function test_a_steward_whose_list_lacks_the_area_above_saves_their_own_area_as_drawn_and_nothing_is_sent(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit']);
        $this->api->fallback('GET', '/api/v1/areas/'.self::wood(), 200, ['hardware' => []] + PlaceScreensTest::area('wood', 'Wood shop', parent: 'building') + self::lines(['alone', 'alone', 'alone']) + self::hours([]));
        $this->api->fallback('GET', '/api/v1/areas', 200, A::list([PlaceScreensTest::area('wood', 'Wood shop', parent: 'building')]));

        $html = (string) $this->get('/admin/areas/'.self::wood())->assertOk()->getContent();
        $form = self::fieldsOf($html);

        $this->assertSame(A::id('building'), $form['areaId'], 'The area it is inside, which the list does not hold, is offered first and stays chosen.');
        $this->assertStringContainsString('<option value="'.A::id('building').'" selected>Building</option>', $html);
        $this->patch('/admin/areas/'.self::wood(), $form)->assertSessionHas('admin.done', 'Nothing changed');
        $this->assertSame([], $this->changes());
    }

    public function test_a_person_who_may_manage_tools_and_not_see_areas_sets_a_tools_age_rules_with_its_area_in_words_and_never_sent(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.create', 'access.tool.delete', 'access.tool.edit']);
        $this->api->fallback('GET', '/api/v1/tools/'.self::saw(), 200, PlaceScreensTest::tool('saw', 'Track saw', ['id' => self::wood(), 'etag' => '"ra47cf0e5b40af1b21ea8e9848e598129"', 'name' => 'Wood shop']) + self::lines(['alone', 'alone', 'alone']));
        $this->api->respond('PUT', '/api/v1/tools/'.self::saw().'/ageLines', 200, ['etag' => self::TAG_ONE] + PlaceScreensTest::tool('saw', 'Track saw') + self::lines(['notAtAll', 'alone', 'alone']));
        $this->api->respond('PATCH', '/api/v1/tools/'.self::saw(), 200, ['etag' => self::TAG_TWO] + PlaceScreensTest::tool('saw', 'Panel saw'));

        $html = (string) $this->get('/admin/tools/'.self::saw())->assertOk()->getContent();
        $form = self::fieldsOf($html);
        $group = self::element($html, 'fieldset[data-testid="placeAreaGroup"]');
        $this->patch('/admin/tools/'.self::saw(), [...$form, 'ageLines' => self::chosen(['notAtAll', 'alone', 'alone'])])->assertRedirect('/admin/tools/'.self::saw());
        $this->patch('/admin/tools/'.self::saw(), [...$form, 'name' => 'Panel saw', 'areaId' => ''])->assertRedirect('/admin/tools/'.self::saw());

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/areas'), 'No list of areas is read.');
        $this->assertTrue($group->hasAttribute('disabled'));
        $this->assertStringContainsString('Wood shop', (string) $group->textContent);
        $this->assertStringContainsString(NoPermission::WORDS, (string) $group->textContent);
        $this->assertArrayNotHasKey('areaId', $form);
        $this->assertSame(['PUT /api/v1/tools/'.self::saw().'/ageLines', 'PATCH /api/v1/tools/'.self::saw()], $this->changes(), 'The age rules alone send no change of the tool.');
        $this->assertSame(['name' => 'Panel saw', 'sessionMode' => 'onAndOff', 'sessionSeconds' => 14400], $this->api->callsTo('PATCH', '/api/v1/tools/'.self::saw())[0]['body'], 'Its area, posted by hand, is not sent.');
    }

    public function test_a_tools_age_rules_alone_changed_send_no_change_of_the_tool(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.create', 'access.tool.delete', 'access.tool.edit', 'access.area.view']);
        $this->scriptTool(self::lines(['alone', 'alone', 'alone']));
        $this->api->respond('PUT', '/api/v1/tools/'.self::saw().'/ageLines', 200, ['etag' => self::TAG_ONE] + PlaceScreensTest::tool('saw', 'Track saw') + self::lines(['notAtAll', 'alone', 'alone']));
        $form = self::fieldsOf((string) $this->get('/admin/tools/'.self::saw())->assertOk()->getContent());

        $this->patch('/admin/tools/'.self::saw(), [...$form, 'ageLines' => self::chosen(['notAtAll', 'alone', 'alone'])])->assertRedirect('/admin/tools/'.self::saw());

        $this->assertSame(['PUT /api/v1/tools/'.self::saw().'/ageLines'], $this->changes());
    }

    public function test_every_hours_row_removed_sends_no_hours_which_is_every_hour(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit']);
        $this->scriptArea(self::lines(['alone', 'alone', 'alone']) + self::hours([self::period('monday', '09:00', '17:00')]));
        $this->api->respond('PUT', '/api/v1/areas/'.self::wood().'/hours', 200, ['etag' => self::TAG_ONE] + self::area() + self::hours([]));
        $form = self::fieldsOf((string) $this->get('/admin/areas/'.self::wood())->assertOk()->getContent());
        unset($form['hours']);

        $this->patch('/admin/areas/'.self::wood(), $form)->assertRedirect('/admin/areas/'.self::wood());

        $this->assertSame(['PUT /api/v1/areas/'.self::wood().'/hours'], $this->changes());
        $this->assertSame(['hours' => []], $this->api->callsTo('PUT', '/api/v1/areas/'.self::wood().'/hours')[0]['body']);
    }

    public function test_after_a_refusal_the_frontend_made_a_second_press_whose_first_call_is_the_hours_goes_with_the_first_tag(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit']);
        $this->api->respond('GET', '/api/v1/areas/'.self::wood(), 200, self::area() + self::lines(['alone', 'alone', 'alone']) + self::hours([]));
        $this->api->respond('GET', '/api/v1/areas/'.self::wood(), 200, ['etag' => self::NEWER] + self::area() + self::lines(['alone', 'alone', 'alone']) + self::hours([self::period('tuesday', '10:00', '12:00')]));
        $this->api->fallback('GET', '/api/v1/areas', 200, A::list([self::area()]));
        $this->api->respond('PUT', '/api/v1/areas/'.self::wood().'/hours', 412, A::refusal('changedSinceRead', self::CHANGED_SINCE));
        $form = self::fieldsOf((string) $this->get('/admin/areas/'.self::wood())->assertOk()->getContent());

        $this->patch('/admin/areas/'.self::wood(), [...$form, 'hours' => [0 => self::period('someday', '07:00', '09:00')]])->assertRedirect('/admin/areas/'.self::wood());
        $this->assertSame([], $this->changes(), 'The frontend refuses the day before sending anything.');
        $again = self::fieldsOf((string) $this->get('/admin/areas/'.self::wood())->assertOk()->getContent());
        $this->patch('/admin/areas/'.self::wood(), [...$again, 'hours' => [0 => self::period('monday', '07:00', '09:00')]])->assertRedirect('/admin/areas/'.self::wood());

        $this->assertSame(['PUT /api/v1/areas/'.self::wood().'/hours'], $this->changes());
        $this->assertSame([self::TAG], $this->tags(), 'The hours go first with the tag the form was first drawn with, so the server refuses them.');
    }

    public function test_age_rules_and_hours_changed_together_ask_one_dialog_and_each_goes_once_after_it(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit']);
        // The area asks an ID check of its own, so the form carries its requirements as the browser sends them.
        $this->scriptArea(self::lines(['alone', 'alone', 'alone']) + self::hours([]), ['requirements' => [['type' => 'identityCheck', 'document' => null, 'from' => null]]]);
        $this->api->respond('PUT', '/api/v1/areas/'.self::wood().'/hours', 200, ['etag' => self::TAG_TWO] + self::area() + self::hours([self::period('monday', '09:00', '17:00')]));
        $form = self::fieldsOf((string) $this->get('/admin/areas/'.self::wood())->assertOk()->getContent());

        $this->sendThroughReauthentication('PUT', '/api/v1/areas/'.self::wood().'/ageLines', 200, ['etag' => self::TAG_ONE] + self::area() + self::lines(['notAtAll', 'alone', 'alone']),
            '/admin/areas/'.self::wood(), 'PATCH', '/admin/areas/'.self::wood(), [...$form, 'ageLines' => self::chosen(['notAtAll', 'alone', 'alone']), 'hours' => [0 => self::period('monday', '09:00', '17:00')]],
            'setAreaAgeLines', ['areaId' => self::wood()])
            ->assertRedirect('/admin/areas/'.self::wood());

        $this->assertSame(['PUT /api/v1/areas/'.self::wood().'/ageLines', 'PUT /api/v1/areas/'.self::wood().'/ageLines', 'PUT /api/v1/areas/'.self::wood().'/hours'], $this->changes(),
            'The hours wait for the dialog and go once, after the age rules.');
        $this->assertSame([self::TAG, self::TAG, self::TAG_ONE], $this->tags());
    }

    public function test_a_dialog_cancelled_sends_nothing(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit']);
        $this->scriptArea(self::lines(['alone', 'alone', 'alone']) + self::hours([]));
        $this->api->respond('PUT', '/api/v1/areas/'.self::wood().'/hours', 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());
        $form = self::fieldsOf((string) $this->get('/admin/areas/'.self::wood())->assertOk()->getContent());

        $this->from('/admin/areas/'.self::wood())->patch('/admin/areas/'.self::wood(), [...$form, 'name' => 'Renamed', 'hours' => [0 => self::period('monday', '09:00', '17:00')]])
            ->assertRedirect('/admin/areas/'.self::wood());
        $dialog = session(Reauthentications::DIALOG_KEY);
        $this->assertIsArray($dialog);
        $this->get('/confirm/cancel?state='.urlencode($dialog['state']))->assertRedirect('/admin/areas/'.self::wood());

        $this->assertSame(['PUT /api/v1/areas/'.self::wood().'/hours'], $this->changes(), 'Nothing is sent but the call refused, and the name never.');
        $this->assertEmpty(session(Reauthentications::SESSION_KEY), 'Nothing waits.');
    }

    /**
     * Script the sample tool as its read answers it, with these lines, and the areas to choose from.
     *
     * @param  array<string, mixed>  $extra  The fields beside the tool's own, its age lines among them.
     */
    private function scriptTool(array $extra): void
    {
        $this->api->fallback('GET', '/api/v1/tools/'.self::saw(), 200, PlaceScreensTest::tool('saw', 'Track saw') + $extra);
        $this->api->fallback('GET', '/api/v1/areas', 200, A::list([self::area()]));
    }

    /**
     * Script the sample area as its read answers it, with these lines and hours, and the areas to choose from.
     *
     * @param  array<string, mixed>  $extra  The fields beside the area's own, its age lines and hours among them.
     * @param  array<string, mixed>  $own  Fields of the area answered in place of its own, as what it requires; none for the sample as it is.
     */
    private function scriptArea(array $extra, array $own = []): void
    {
        $this->api->fallback('GET', '/api/v1/areas/'.self::wood(), 200, $own + self::area() + $extra);
        $this->api->fallback('GET', '/api/v1/areas', 200, A::list([self::area()]));
    }

    /**
     * The sample area as the API answers it, with no hardware.
     *
     * @param  string  $name  Its name.
     * @return array<string, mixed>
     */
    private static function area(string $name = 'Wood shop'): array
    {
        return ['hardware' => []] + PlaceScreensTest::area('wood', $name);
    }

    /**
     * The sample area's id.
     */
    private static function wood(): string
    {
        return A::id('wood');
    }

    /**
     * The sample tool's id.
     */
    private static function saw(): string
    {
        return A::id('saw');
    }

    /**
     * A place's age lines as the API answers them, for the three bands under 16, 16 to 17 and 18 and over.
     *
     * @param  list<string>  $inForce  Each band's line in force.
     * @param  list<?array<string, string>>  $from  The area above that sets each band's line in force; null for none.
     * @param  ?list<string>  $own  Each band's own line; the line in force where null.
     * @return array<string, mixed>
     */
    private static function lines(array $inForce, array $from = [null, null, null], ?array $own = null): array
    {
        $lines = [];
        foreach ([[0, 16], [16, 18], [18, null]] as $at => [$fromAge, $untilAge]) {
            $lines[] = ['fromAge' => $fromAge, 'untilAge' => $untilAge, 'line' => ($own ?? $inForce)[$at], 'lineInForce' => $inForce[$at], 'lineInForceFrom' => $from[$at]];
        }

        return ['etag' => '"r43c73317b7dcbbc6fc90648c3415d47b"', 'ageLines' => $lines];
    }

    /**
     * The group Age rules as Save sends it for the three bands, by the age each starts at.
     *
     * @param  list<string>  $chosen  The line chosen for each band.
     * @return array<int, array{line: string}>
     */
    private static function chosen(array $chosen): array
    {
        $form = [];
        foreach ([0, 16, 18] as $at => $fromAge) {
            $form[$fromAge] = ['line' => $chosen[$at]];
        }

        return $form;
    }

    /**
     * An area's hours as its read answers them.
     *
     * @param  list<array<string, string>>  $own  Its own periods.
     * @return array<string, mixed>
     */
    private static function hours(array $own): array
    {
        return ['etag' => '"r8811198547c8fafa60efd044e56437cf"', 'hours' => $own, 'hoursAbove' => []];
    }

    /**
     * A period as the API answers it, and as a row of the form sends it.
     *
     * @param  string  $day  Its day.
     * @param  string  $opens  When it opens.
     * @param  string  $closes  When it closes.
     * @return array{dayOfWeek: string, opens: string, closes: string}
     */
    private static function period(string $day, string $opens, string $closes): array
    {
        return ['dayOfWeek' => $day, 'opens' => $opens, 'closes' => $closes];
    }

    /**
     * The changes sent to the API, each as its method and path, in order.
     *
     * @return list<string>
     */
    private function changes(): array
    {
        return array_values(array_map(static fn (array $call): string => $call['method'].' '.$call['path'],
            array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => $call['method'] !== 'GET' && ! str_starts_with($call['path'], '/api/v1/frontendReauthentications'))));
    }

    /**
     * The tag each change was sent with, in order.
     *
     * @return list<?string>
     */
    private function tags(): array
    {
        return array_values(array_map(static fn (array $call): ?string => $call['headers']['If-Match'] ?? null,
            array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => $call['method'] !== 'GET' && ! str_starts_with($call['path'], '/api/v1/frontendReauthentications'))));
    }

    /**
     * Assert that each piece stands in the text, in this order.
     *
     * @param  string  $text  The text.
     * @param  list<string>  $pieces  The pieces.
     */
    private function assertInOrder(string $text, array $pieces): void
    {
        $at = 0;
        foreach ($pieces as $piece) {
            $found = strpos($text, $piece, $at);
            $this->assertNotFalse($found, 'In order: '.$piece);
            $at = $found + strlen($piece);
        }
    }

    /**
     * What the browser sends of the form as drawn: every field not disabled, a box or a choice only where
     * it is checked, nothing of a row's template, and neither its method nor its token, which the test's
     * own call carries.
     *
     * @param  string  $html  The form's page.
     * @return array<string, mixed>
     */
    public static function fieldsOf(string $html): array
    {
        $form = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('form[data-testid="placeForm"]');
        self::assertNotNull($form, 'The page draws the form.');
        $pairs = [];
        foreach ($form->querySelectorAll('input, select, textarea') as $field) {
            $type = $field->getAttribute('type') ?? 'text';
            if (! $field->hasAttribute('name') || in_array($field->getAttribute('name'), ['_method', '_token'], true) || $field->hasAttribute('disabled') || $field->closest('fieldset[disabled]') !== null || $field->closest('template') !== null
                || $type === 'submit' || (in_array($type, ['checkbox', 'radio'], true) && ! $field->hasAttribute('checked'))) {
                continue;
            }
            $value = match ($field->tagName) {
                'TEXTAREA' => (string) $field->textContent,
                'SELECT' => (string) (($field->querySelector('option[selected]') ?? $field->querySelector('option'))?->getAttribute('value') ?? ''),
                default => (string) ($field->getAttribute('value') ?? ''),
            };
            $pairs[] = rawurlencode((string) $field->getAttribute('name')).'='.rawurlencode($value);
        }
        parse_str(implode('&', $pairs), $fields);

        /** @var array<string, mixed> $fields Each field by its name, nested as PHP reads a form. */
        return $fields;
    }

    /**
     * The one element of a page that a selector finds.
     *
     * @param  string  $html  The page.
     * @param  string  $selector  The selector.
     */
    private static function element(string $html, string $selector): Element
    {
        $element = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector($selector);
        self::assertNotNull($element, 'The page draws '.$selector.'.');

        return $element;
    }
}
