<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Memberships\ShowPlan;
use App\Http\Middleware\AnswerModal;
use App\Support\Admin\SeveralCallSave;
use App\Support\Kit\NoPermission;
use App\Support\Kit\Repeater;
use Dom\Element;
use Dom\HTMLDocument;
use Tests\Support\InPlace;

/**
 * A plan's areas and hours (docs/design.md MEM-3, ACC-16), with the client faked: the groups Areas and
 * Hours of the plan's one Edit and of the new plan's form, and the Areas and Hours cards beside the Edit,
 * which have no press of their own. Areas is a tick for each area as their tree, a retired one the plan
 * grants ticked and marked; Hours a row for each period and one to add. Save sends the plan's fields, then
 * the areas, then the hours, each only where its group changed, each with the tag the call before
 * answered; a group the person may not change is drawn disabled with the kit's sentence and never sent; a
 * call refused after an earlier one saved draws the form with the plan's tag as it stands and what was
 * typed, the refusal at its field and the line that the other changes were saved; a refusal with nothing
 * saved, the frontend's own included, draws the form with the tag and the groups as they were sent, so a
 * press again over a change made meanwhile is refused. The old forms of their own are gone.
 */
final class PlanAccessLimitsScreensTest extends AdminTestCase
{
    private const string PLAN = 'PlanPlanPlanPlanPlan01';

    /** The page of the plan. */
    private const string PAGE = '/admin/plans/'.self::PLAN;

    /** The plan in the API. */
    private const string PATH = '/api/v1/plans/'.self::PLAN;

    /** The version tag of a plan as {@see plan()} gives it. */
    private const string PLAN_TAG = '"r0024204e8560936eef9b5d4c5f915194"';

    /** The version tag of the plan after the first call of a save. */
    private const string TAG_ONE = '"r1111111111111111111111111111aaaa"';

    /** The version tag of the plan after the second call of a save. */
    private const string TAG_TWO = '"r2222222222222222222222222222bbbb"';

    public function test_the_areas_card_says_every_area_and_the_hours_card_every_hour_where_the_plan_names_none_and_neither_has_a_press(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MoneyPlanManage, PermissionKey::AccessAreaView);
        $this->scriptPlan(self::plan(self::PLAN));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="everyArea">Every area</p>', InPlace::part($html, 'planAreas'));
        $this->assertStringContainsString('data-testid="everyHour">Every hour</p>', InPlace::part($html, 'planHours'));
        $this->assertStringNotContainsString('editPlanAreas', $html);
        $this->assertStringNotContainsString('editPlanHours', $html);
        $this->assertStringNotContainsString('/areas/edit', $html);
        $this->assertStringNotContainsString('/hours/edit', $html);
    }

    public function test_the_cards_name_each_area_with_a_link_to_its_page_and_each_period_in_words(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MoneyPlanManage, PermissionKey::AccessAreaView);
        $this->scriptPlan(self::plan(self::PLAN, ['areas' => [self::summary('laser', 'Glass shop'), self::summary('wood', 'Wood shop')],
            'hours' => [self::period('monday', '09:00', '17:00'), self::period('friday', '18:00', '24:00')]]));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<a href="http://localhost/admin/areas/'.self::id('laser').'">Glass shop</a>.*<a href="http://localhost/admin/areas/'.self::id('wood').'">Wood shop</a>#s', InPlace::part($html, 'planAreas'));
        $this->assertMatchesRegularExpression('#<li data-testid="hoursPeriod">Monday 9:00 am – 5:00 pm</li>\s*<li data-testid="hoursPeriod">Friday 6:00 pm – midnight</li>#', InPlace::part($html, 'planHours'));
    }

    public function test_the_plans_edit_draws_the_group_areas_as_the_tree_and_the_group_hours_as_rows_after_its_own_fields(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MoneyPlanManage, PermissionKey::AccessAreaView);
        $this->scriptPlan(self::plan(self::PLAN, ['areas' => [self::summary('old', 'Old shop'), self::summary('wood', 'Wood shop')],
            'hours' => [self::period('monday', '09:00', '17:00'), self::period('tuesday', '09:00', '17:00')]]));

        $page = $this->get(self::PAGE)->assertOk();

        $form = (string) self::element((string) $page->getContent(), 'form[data-testid="planForm"]')->outerHTML;
        $this->assertInOrder($form, ['name="name"', '<legend class="form-label">Areas</legend>', 'An area includes everything inside it. Leave every box empty to grant every area.',
            'A retired area that is unticked and saved can\'t be granted again.', 'Building', 'Glass shop', 'Wood shop', 'Old shop (retired)',
            '<legend class="form-label">Hours</legend>', 'Use 24-hour time', 'Remove', '+ Add hours', 'Save the plan']);
        $this->assertMatchesRegularExpression('#<label class="form-check mh-inside-1">\s*<input class="form-check-input" type="checkbox" name="areaIds\[\]" value="'.self::id('wood').'" checked#', $form, 'An area is stepped in under the area it is inside, ticked where the plan grants it.');
        $this->assertMatchesRegularExpression('#value="'.self::id('old').'" checked#', $form, 'A retired area the plan grants is ticked, so a save keeps it.');
        $this->assertMatchesRegularExpression('#value="'.self::id('laser').'"\s+data-testid#', $form, 'An area the plan does not grant is not ticked.');
        $this->assertStringNotContainsString('Gone shop', $form, 'A retired area the plan does not grant is not offered.');
        $rows = (string) preg_replace('#<template[^>]*data-mh-repeater-template[^>]*>.*?</template>#s', '', $form);
        $this->assertSame(2, substr_count($rows, 'data-testid="hoursRow"'), 'A row for each period, and no empty one.');
        $this->assertMatchesRegularExpression('#name="hours\[1\]\[dayOfWeek\]">.*?<option value="tuesday" selected[^>]*>Tuesday</option>#s', $rows);
        $this->assertSame(1, substr_count($form, '<input type="hidden" name="etag"'), 'One tag, the plan\'s, for the one save.');
        $this->assertFalse(self::element($form, 'fieldset[data-testid="planAreasGroup"]')->hasAttribute('disabled'));
        $this->assertFalse(self::element($form, 'fieldset[data-testid="planHoursGroup"]')->hasAttribute('disabled'));
    }

    public function test_a_form_sent_as_drawn_calls_nothing_and_ticks_in_another_order_are_no_change(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MoneyPlanManage, PermissionKey::AccessAreaView);
        $this->scriptPlan(self::plan(self::PLAN, ['areas' => [self::summary('laser', 'Glass shop'), self::summary('wood', 'Wood shop')], 'hours' => [self::period('monday', '09:00', '17:00')]]));
        $form = self::fieldsOf((string) $this->get(self::PAGE)->assertOk()->getContent());
        $ticked = is_array($form['areaIds'] ?? null) ? $form['areaIds'] : [];

        $this->post(self::PAGE, $form)->assertSessionHas('admin.done', 'Nothing was changed.');
        $this->post(self::PAGE, [...$form, 'areaIds' => array_reverse($ticked)])->assertSessionHas('admin.done', 'Nothing was changed.');

        $this->assertCount(2, $ticked);
        $this->assertSame([], $this->changes());
    }

    public function test_only_the_group_that_changed_is_sent_with_the_tag_the_form_was_drawn_with(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MoneyPlanManage, PermissionKey::AccessAreaView);
        $this->scriptPlan(self::plan(self::PLAN, ['hours' => [self::period('monday', '09:00', '17:00')]]));
        $this->api->answer('PUT', self::PATH.'/hours', 200, self::plan(self::PLAN, ['etag' => self::TAG_ONE]));
        $form = self::fieldsOf((string) $this->get(self::PAGE)->assertOk()->getContent());

        $this->post(self::PAGE, [...$form, 'hours' => [0 => self::period('monday', '09:00', '17:00'), 2 => self::period('saturday', ' 10:00', '24:00')]])
            ->assertRedirect(self::PAGE)->assertSessionHas('admin.done', 'The plan was changed.');

        $this->assertSame(['PUT '.self::PATH.'/hours'], $this->changes());
        $this->assertSame([self::PLAN_TAG], $this->tags());
        $this->assertSame(['hours' => [self::period('monday', '09:00', '17:00'), self::period('saturday', '10:00', '24:00')]], $this->api->callsTo('PUT', self::PATH.'/hours')[0]['body']);
    }

    public function test_a_save_sends_the_plan_then_its_areas_then_its_hours_each_with_the_tag_the_call_before_answered(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MoneyPlanManage, PermissionKey::AccessAreaView);
        $this->scriptPlan(self::plan(self::PLAN, ['areas' => [self::summary('wood', 'Wood shop')]]));
        $this->api->answer('PATCH', self::PATH, 200, self::plan(self::PLAN, ['etag' => self::TAG_ONE, 'name' => 'Renamed']));
        $this->api->answer('PUT', self::PATH.'/areas', 200, self::plan(self::PLAN, ['etag' => self::TAG_TWO, 'name' => 'Renamed']));
        $this->api->answer('PUT', self::PATH.'/hours', 200, self::plan(self::PLAN, ['etag' => '"r3333333333333333333333333333cccc"', 'name' => 'Renamed']));
        $form = self::fieldsOf((string) $this->get(self::PAGE)->assertOk()->getContent());

        $this->post(self::PAGE, [...$form, 'name' => 'Renamed', 'areaIds' => [self::id('laser')], 'hours' => [0 => self::period('sunday', '12:00', '18:00')]])
            ->assertRedirect(self::PAGE)->assertSessionHas('admin.done', 'The plan was changed.');

        $this->assertSame(['PATCH '.self::PATH, 'PUT '.self::PATH.'/areas', 'PUT '.self::PATH.'/hours'], $this->changes());
        $this->assertSame([self::PLAN_TAG, self::TAG_ONE, self::TAG_TWO], $this->tags());
        $this->assertSame(['name' => 'Renamed'], $this->api->callsTo('PATCH', self::PATH)[0]['body']);
        $this->assertSame(['areaIds' => [self::id('laser')]], $this->api->callsTo('PUT', self::PATH.'/areas')[0]['body']);
        $this->assertSame(['hours' => [self::period('sunday', '12:00', '18:00')]], $this->api->callsTo('PUT', self::PATH.'/hours')[0]['body']);
    }

    public function test_no_area_ticked_where_some_were_granted_sends_an_empty_list(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MoneyPlanManage, PermissionKey::AccessAreaView);
        $this->scriptPlan(self::plan(self::PLAN, ['areas' => [self::summary('wood', 'Wood shop')]]));
        $this->api->answer('PUT', self::PATH.'/areas', 200, self::plan(self::PLAN, ['etag' => self::TAG_ONE]));
        $form = self::fieldsOf((string) $this->get(self::PAGE)->assertOk()->getContent());
        unset($form['areaIds']);

        $this->post(self::PAGE, $form)->assertRedirect(self::PAGE);

        $this->assertSame(['areaIds' => []], $this->api->callsTo('PUT', self::PATH.'/areas')[0]['body']);
    }

    public function test_hours_refused_after_the_plan_and_its_areas_saved_draw_the_form_from_the_plan_with_the_hours_typed_and_the_refusal_beside_its_row(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MoneyPlanManage, PermissionKey::AccessAreaView);
        $this->scriptPlan(self::plan(self::PLAN));
        $form = self::fieldsOf((string) $this->get(self::PAGE)->assertOk()->getContent());
        $now = self::plan(self::PLAN, ['etag' => self::TAG_TWO, 'name' => 'Renamed', 'areas' => [self::summary('wood', 'Wood shop')]]);
        $this->api->answer('PATCH', self::PATH, 200, self::plan(self::PLAN, ['etag' => self::TAG_ONE, 'name' => 'Renamed']));
        $this->api->answer('PUT', self::PATH.'/areas', 200, $now);
        $this->api->answer('PUT', self::PATH.'/hours', 400, self::refusal('malformed', 'A period has to close after it opens.', ['hours.1.closes' => 'Give a time after it opens.']));
        $this->api->always('GET', self::PATH, 200, $now);

        $this->post(self::PAGE, [...$form, 'name' => 'Renamed', 'areaIds' => [self::id('wood')], 'hours' => [
            0 => self::period('monday', '', ''),
            1 => self::period('monday', '09:00', '17:00'),
            2 => self::period('friday', '18:00', '07:00'),
        ]])->assertRedirect(self::PAGE);

        $this->assertSame([self::PLAN_TAG, self::TAG_ONE, self::TAG_TWO], $this->tags());
        $page = $this->get(self::PAGE)->assertOk();
        $html = (string) $page->getContent();
        $page->assertSeeInOrder(['A period has to close after it opens.', 'data-testid="othersSaved">'.SeveralCallSave::OTHERS_SAVED.'</div>', 'value="Renamed"'], false);
        $this->assertStringContainsString('name="hours[2][closes]" value="07:00"', $html, 'What was typed in the refused group is kept.');
        $this->assertMatchesRegularExpression('#name="hours\[2\]\[closes\]" value="07:00".*?data-testid="hoursRowFault">Give a time after it opens.</div>#s', $html, 'The refusal is drawn beside the row it came from, the third on the form.');
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::TAG_TWO).'">', $html, 'The form carries the tag of the plan as it now stands.');
        $this->assertStringContainsString('name="drawnAreas" value="'.self::id('wood').'"', $html, 'The areas are drawn as they now stand.');
    }

    public function test_areas_refused_after_the_plan_saved_keep_what_was_ticked_and_the_hours_still_to_come(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MoneyPlanManage, PermissionKey::AccessAreaView);
        $this->scriptPlan(self::plan(self::PLAN));
        $form = self::fieldsOf((string) $this->get(self::PAGE)->assertOk()->getContent());
        $now = self::plan(self::PLAN, ['etag' => self::TAG_ONE, 'name' => 'Renamed']);
        $this->api->answer('PATCH', self::PATH, 200, $now);
        $this->api->answer('PUT', self::PATH.'/areas', 422, self::refusal('unknownReference', 'One of the areas is not one you can choose.', ['areaIds.1' => 'This area is not one you can choose.']));
        $this->api->always('GET', self::PATH, 200, $now);

        $this->post(self::PAGE, [...$form, 'name' => 'Renamed', 'areaIds' => [self::id('laser'), self::id('wood')], 'hours' => [0 => self::period('sunday', '12:00', '18:00')]])
            ->assertRedirect(self::PAGE);

        $this->assertSame(['PATCH '.self::PATH, 'PUT '.self::PATH.'/areas'], $this->changes(), 'Nothing is sent after the refusal.');
        $html = (string) $this->get(self::PAGE)->assertOk()->assertSee('data-testid="othersSaved"', false)->getContent();
        $this->assertMatchesRegularExpression('#value="'.self::id('laser').'" checked#', $html, 'What was ticked is kept.');
        $this->assertMatchesRegularExpression('#value="'.self::id('wood').'" checked data-testid="planArea">\s*<span class="form-check-label">Wood shop</span>\s*</label>\s*<div class="invalid-feedback d-block" data-testid="planAreaFault">This area is not one you can choose.</div>#', $html, 'It is drawn beside the tick it names.');
        $this->assertStringContainsString('name="hours[0][opens]" value="12:00"', $html, 'The hours still to come are kept as typed.');
    }

    public function test_after_a_refusal_the_frontend_made_a_second_press_over_areas_widened_meanwhile_goes_with_the_first_tag_and_strips_nothing(): void
    {
        $sent = $this->pressAgainAfterAMistypedPrice(
            self::plan(self::PLAN, ['areas' => [self::summary('wood', 'Wood shop')]]),
            self::plan(self::PLAN, ['etag' => self::TAG_ONE, 'areas' => [self::summary('laser', 'Glass shop'), self::summary('wood', 'Wood shop')]]),
        );

        $this->assertSame(self::id('wood'), $sent['drawnAreas'], 'The areas as first drawn come back with the form.');
        $this->assertSame([self::id('wood')], $sent['areaIds']);
    }

    public function test_after_a_refusal_the_frontend_made_a_second_press_over_areas_and_hours_narrowed_meanwhile_goes_with_the_first_tag_and_widens_nothing(): void
    {
        $sent = $this->pressAgainAfterAMistypedPrice(
            self::plan(self::PLAN),
            self::plan(self::PLAN, ['etag' => self::TAG_ONE, 'areas' => [self::summary('wood', 'Wood shop')], 'hours' => [self::period('monday', '09:00', '17:00')]]),
        );

        $this->assertSame('', $sent['drawnAreas'], 'Every area, as first drawn, comes back with the form.');
        $this->assertSame('', $sent['drawnHours'], 'Every hour, as first drawn, comes back with the form.');
        $this->assertArrayNotHasKey('areaIds', $sent);
    }

    public function test_areas_are_drawn_disabled_for_who_may_not_see_areas_and_never_sent(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MoneyPlanManage);
        $this->scriptPlan(self::plan(self::PLAN, ['areas' => [self::summary('wood', 'Wood shop')]]));
        $this->api->answer('PATCH', self::PATH, 200, self::plan(self::PLAN, ['etag' => self::TAG_ONE]));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $form = self::fieldsOf($html);
        $this->post(self::PAGE, [...$form, 'name' => 'Renamed', 'drawnAreas' => self::id('wood'), 'areaIds' => [self::id('laser')]])->assertRedirect(self::PAGE);

        $group = self::element($html, 'fieldset[data-testid="planAreasGroup"]');
        $this->assertTrue($group->hasAttribute('disabled'));
        $this->assertStringContainsString(NoPermission::WORDS, (string) $group->textContent);
        $this->assertMatchesRegularExpression('#value="'.self::id('wood').'" checked#', (string) $group->outerHTML, 'What the plan grants is drawn, unchanged.');
        $this->assertArrayNotHasKey('drawnAreas', $form, 'The browser sends nothing of a disabled group.');
        $this->assertFalse(self::element($html, 'fieldset[data-testid="planHoursGroup"]')->hasAttribute('disabled'));
        $this->assertStringNotContainsString('/admin/areas/'.self::id('wood'), $html, 'The area\'s name carries no link.');
        $this->assertSame(['PATCH '.self::PATH], $this->changes(), 'The areas are never sent, even where they arrive.');
    }

    public function test_the_whole_form_and_each_group_are_drawn_disabled_for_who_may_not_manage_plans(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::AccessAreaView);
        $this->scriptPlan(self::plan(self::PLAN));

        $page = $this->get(self::PAGE)->assertOk();
        $html = (string) $page->getContent();

        self::assertControlDisabled($page, 'savePlan');
        foreach (['planAreasGroup', 'planHoursGroup'] as $group) {
            $fieldset = self::element($html, 'fieldset[data-testid="'.$group.'"]');
            $this->assertTrue($fieldset->hasAttribute('disabled'));
            $this->assertStringContainsString(NoPermission::WORDS, (string) $fieldset->textContent);
        }
        $page->assertSee('Every area')->assertSee('Every hour');
    }

    public function test_saving_acts_in_place_and_redraws_the_cards_and_the_form_with_the_new_tag(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MoneyPlanManage, PermissionKey::AccessAreaView);
        $after = self::plan(self::PLAN, ['etag' => self::TAG_ONE, 'hours' => [self::period('saturday', '10:00', '24:00')]]);
        $this->api->answer('PUT', self::PATH.'/hours', 200, $after);
        $this->scriptPlan($after);
        $form = [...self::drawnForm(), 'hours' => [0 => self::period('saturday', '10:00', '24:00')]];

        $this->call('POST', self::PAGE, $form, [], [], InPlace::pressed(ShowPlan::PLAN, url(self::PAGE)))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, url(self::PAGE));

        $redrawn = (string) $this->get(self::PAGE, InPlace::read(ShowPlan::PLAN))->assertOk()->getContent();
        $parts = InPlace::parts($redrawn, ShowPlan::PLAN);
        $this->assertStringContainsString('Saturday 10:00 am – midnight', $parts['planHours']);
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::TAG_ONE).'">', $parts['planEdit']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">The plan was changed.</div>', $redrawn);
    }

    public function test_add_hours_with_script_off_saves_nothing_and_draws_the_form_with_one_row_more(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MoneyPlanManage, PermissionKey::AccessAreaView);
        $this->scriptPlan(self::plan(self::PLAN));

        $this->post(self::PAGE, [...self::drawnForm(), 'hours' => [0 => self::period('monday', '09:00', '17:00')], Repeater::FIELD => 'add hours'])->assertRedirect(self::PAGE);

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $this->assertSame([], $this->changes());
        $this->assertStringContainsString('name="hours[0][opens]" value="09:00"', $html);
        $this->assertStringContainsString('name="hours[1][opens]" value=""', $html);
    }

    public function test_the_old_forms_of_areas_and_hours_are_gone(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MoneyPlanManage, PermissionKey::AccessAreaView);

        $this->get(self::PAGE.'/areas/edit')->assertNotFound();
        $this->get(self::PAGE.'/hours/edit')->assertNotFound();
        $this->assertContains($this->put(self::PAGE.'/areas', ['areaIds' => [], 'etag' => self::PLAN_TAG])->getStatusCode(), [404, 405], 'Nothing takes the areas alone.');
        $this->assertContains($this->put(self::PAGE.'/hours', ['hours' => [], 'etag' => self::PLAN_TAG])->getStatusCode(), [404, 405], 'Nothing takes the hours alone.');
        $this->assertSame([], $this->changes());
    }

    public function test_a_new_plan_offers_both_groups_and_sends_its_areas_and_hours_after_it_is_made_with_the_tag_each_call_answered(): void
    {
        $this->holding(PermissionKey::MoneyPlanManage, PermissionKey::AccessAreaView);
        $this->scriptAreas();
        $this->api->answer('POST', '/api/v1/plans', 201, self::plan(self::PLAN));
        $this->api->answer('PUT', self::PATH.'/areas', 200, self::plan(self::PLAN, ['etag' => self::TAG_ONE]));
        $this->api->answer('PUT', self::PATH.'/hours', 200, self::plan(self::PLAN, ['etag' => self::TAG_TWO]));

        $html = (string) $this->get('/admin/plans/new')->assertOk()->getContent();
        $this->assertInOrder($html, ['name="name"', '<legend class="form-label">Areas</legend>', 'Glass shop', '<legend class="form-label">Hours</legend>', '+ Add hours', 'Create the plan']);
        $this->assertStringContainsString('data-mh-modal-width="full"', $html, 'A form of several groups is full width.');
        $form = self::fieldsOf($html);
        $this->post('/admin/plans', [...$form, 'name' => 'Plan A', 'price' => ['amount' => '25', 'currency' => 'USD'], 'term' => 'monthly', 'gracePeriodDays' => '14', 'idempotencyKey' => str_repeat('ab', 16),
            'areaIds' => [self::id('laser')], 'hours' => [0 => self::period('monday', '09:00', '17:00')]])
            ->assertRedirect(self::PAGE)->assertSessionHas('admin.done', 'The plan was created.');

        $this->assertSame(['POST /api/v1/plans', 'PUT '.self::PATH.'/areas', 'PUT '.self::PATH.'/hours'], $this->changes());
        $this->assertSame([null, self::PLAN_TAG, self::TAG_ONE], $this->tags());
        $this->assertSame(['areaIds' => [self::id('laser')]], $this->api->callsTo('PUT', self::PATH.'/areas')[0]['body']);
    }

    public function test_a_new_plan_with_no_area_ticked_and_no_hours_is_made_alone(): void
    {
        $this->holding(PermissionKey::MoneyPlanManage, PermissionKey::AccessAreaView);
        $this->scriptAreas();
        $this->api->answer('POST', '/api/v1/plans', 201, self::plan(self::PLAN));
        $form = self::fieldsOf((string) $this->get('/admin/plans/new')->assertOk()->getContent());

        $this->post('/admin/plans', [...$form, 'name' => 'Plan A', 'price' => ['amount' => '25', 'currency' => 'USD'], 'term' => 'monthly', 'gracePeriodDays' => '14'])->assertRedirect(self::PAGE);

        $this->assertSame(['POST /api/v1/plans'], $this->changes());
    }

    public function test_hours_refused_once_a_new_plan_was_made_say_it_was_created_and_go_to_the_plans_edit_with_what_was_typed(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MoneyPlanManage, PermissionKey::AccessAreaView);
        $this->scriptAreas();
        $this->api->answer('POST', '/api/v1/plans', 201, self::plan(self::PLAN, ['name' => 'Plan A']));
        $this->api->answer('PUT', self::PATH.'/hours', 400, self::refusal('malformed', 'A period has to close after it opens.', ['hours.0.closes' => 'Give a time after it opens.']));
        $this->api->always('GET', self::PATH, 200, self::plan(self::PLAN, ['name' => 'Plan A']));
        $form = self::fieldsOf((string) $this->get('/admin/plans/new')->assertOk()->getContent());

        $this->post('/admin/plans', [...$form, 'name' => 'Plan A', 'price' => ['amount' => '25', 'currency' => 'USD'], 'term' => 'monthly', 'gracePeriodDays' => '14',
            'hours' => [0 => self::period('friday', '18:00', '07:00')]])->assertRedirect(self::PAGE);

        $this->assertSame(['POST /api/v1/plans', 'PUT '.self::PATH.'/hours'], $this->changes());
        $this->assertSame([null, self::PLAN_TAG], $this->tags());
        $page = $this->get(self::PAGE)->assertOk();
        $page->assertSeeInOrder(['data-testid="done">The plan was created.</div>', 'A period has to close after it opens.', SeveralCallSave::OTHERS_SAVED, 'value="Plan A"'], false);
        $this->assertMatchesRegularExpression('#name="hours\[0\]\[closes\]" value="07:00".*?data-testid="hoursRowFault">Give a time after it opens.</div>#s', (string) $page->getContent());
    }

    public function test_areas_refused_once_a_new_plan_was_made_keep_what_was_typed_and_the_second_press_changes_the_plan_never_makes_another(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MoneyPlanManage, PermissionKey::AccessAreaView);
        $this->scriptAreas();
        $this->api->answer('POST', '/api/v1/plans', 201, self::plan(self::PLAN, ['name' => 'Plan A']));
        $this->api->answer('PUT', self::PATH.'/areas', 422, self::refusal('unknownReference', 'One of the areas is not one you can choose.', ['areaIds.0' => 'This area is not one you can choose.']));
        $this->api->answer('PATCH', self::PATH, 200, self::plan(self::PLAN, ['etag' => self::TAG_ONE, 'name' => 'Plan A']));
        $this->api->answer('PUT', self::PATH.'/areas', 200, self::plan(self::PLAN, ['etag' => self::TAG_TWO, 'name' => 'Plan A']));
        $this->api->answer('PUT', self::PATH.'/hours', 200, self::plan(self::PLAN, ['etag' => self::TAG_TWO, 'name' => 'Plan A']));
        $this->api->always('GET', self::PATH, 200, self::plan(self::PLAN, ['name' => 'Plan A']));
        $form = self::fieldsOf((string) $this->get('/admin/plans/new')->assertOk()->getContent());

        $this->post('/admin/plans', [...$form, 'name' => 'Plan A', 'price' => ['amount' => '25', 'currency' => 'USD'], 'term' => 'monthly', 'gracePeriodDays' => '14',
            'areaIds' => [self::id('laser')], 'hours' => [0 => self::period('monday', '09:00', '17:00')]])->assertRedirect(self::PAGE);
        $page = $this->get(self::PAGE)->assertOk();
        $html = (string) $page->getContent();
        $page->assertSeeInOrder(['data-testid="done">The plan was created.</div>', 'One of the areas is not one you can choose.', SeveralCallSave::SOME_SAVED], false);
        $this->assertMatchesRegularExpression('#value="'.self::id('laser').'" checked#', $html, 'What was ticked is kept.');
        $this->assertStringContainsString('name="hours[0][opens]" value="09:00"', $html, 'The hours still to come are kept as typed.');
        $before = count($this->changes());
        $this->post(self::PAGE, [...self::fieldsOf($html), 'areaIds' => [self::id('wood')]])->assertRedirect(self::PAGE)->assertSessionHas('admin.done', 'The plan was changed.');

        $this->assertSame(['POST /api/v1/plans', 'PUT '.self::PATH.'/areas'], array_slice($this->changes(), 0, $before));
        $this->assertNotContains('POST /api/v1/plans', array_slice($this->changes(), $before), 'The second press changes the plan made and never makes another.');
        $this->assertContains('PUT '.self::PATH.'/areas', array_slice($this->changes(), $before));
        $this->assertSame(self::PLAN_TAG, array_slice($this->tags(), $before)[0], 'It goes with the plan\'s tag as it stands after the first press.');
    }

    public function test_a_new_plan_pressed_again_with_the_same_key_after_it_saved_whole_says_it_was_created(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MoneyPlanManage, PermissionKey::AccessAreaView);
        $this->scriptAreas();
        $made = self::plan(self::PLAN, ['name' => 'Plan A']);
        $whole = self::plan(self::PLAN, ['etag' => self::TAG_ONE, 'name' => 'Plan A', 'areas' => [self::summary('laser', 'Glass shop')]]);
        $this->api->answer('POST', '/api/v1/plans', 201, $made);
        $this->api->answer('PUT', self::PATH.'/areas', 200, $whole);
        $this->api->answer('POST', '/api/v1/plans', 201, $made);
        $this->api->answer('PUT', self::PATH.'/areas', 412, self::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->always('GET', self::PATH, 200, $whole);
        $form = self::fieldsOf((string) $this->get('/admin/plans/new')->assertOk()->getContent());
        $typed = [...$form, 'name' => 'Plan A', 'price' => ['amount' => '25', 'currency' => 'USD'], 'term' => 'monthly', 'gracePeriodDays' => '14', 'areaIds' => [self::id('laser')]];

        $this->post('/admin/plans', $typed)->assertRedirect(self::PAGE)->assertSessionHas('admin.done', 'The plan was created.');
        $this->post('/admin/plans', $typed)->assertRedirect(self::PAGE)->assertSessionHas('admin.done', 'The plan was created.');

        $this->get(self::PAGE)->assertOk()->assertDontSee('Someone changed this since you opened it.')->assertDontSee('data-testid="othersSaved"', false);
        $keys = array_map(static fn (array $call): ?string => $call['headers']['Idempotency-Key'] ?? null, $this->api->callsTo('POST', '/api/v1/plans'));
        $this->assertSame([$form['idempotencyKey'], $form['idempotencyKey']], $keys, 'Both presses carry the one key, so the server makes one plan.');
    }

    public function test_hours_rows_in_another_order_are_no_change(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MoneyPlanManage, PermissionKey::AccessAreaView);
        $this->scriptPlan(self::plan(self::PLAN, ['hours' => [self::period('monday', '09:00', '17:00'), self::period('friday', '18:00', '24:00')]]));
        $form = self::fieldsOf((string) $this->get(self::PAGE)->assertOk()->getContent());

        $this->post(self::PAGE, [...$form, 'hours' => [0 => self::period('friday', '18:00', '24:00'), 1 => self::period('monday', '09:00', '17:00'), 2 => self::period('monday', '', '')]])
            ->assertSessionHas('admin.done', 'Nothing was changed.');

        $this->assertSame([], $this->changes());
    }

    public function test_a_stale_refusal_after_an_earlier_call_saved_draws_the_form_from_the_plan_as_it_now_stands(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MoneyPlanManage, PermissionKey::AccessAreaView);
        $this->scriptPlan(self::plan(self::PLAN));
        $form = self::fieldsOf((string) $this->get(self::PAGE)->assertOk()->getContent());
        $now = self::plan(self::PLAN, ['etag' => self::TAG_TWO, 'name' => 'Renamed', 'areas' => [self::summary('wood', 'Wood shop')]]);
        $this->api->answer('PATCH', self::PATH, 200, self::plan(self::PLAN, ['etag' => self::TAG_ONE, 'name' => 'Renamed']));
        $this->api->answer('PUT', self::PATH.'/areas', 412, self::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->always('GET', self::PATH, 200, $now);

        $this->post(self::PAGE, [...$form, 'name' => 'Renamed', 'areaIds' => [self::id('laser')], 'hours' => [0 => self::period('sunday', '12:00', '18:00')]])->assertRedirect(self::PAGE);

        $this->assertSame(['PATCH '.self::PATH, 'PUT '.self::PATH.'/areas'], $this->changes(), 'Nothing is sent after the refusal.');
        $page = $this->get(self::PAGE)->assertOk();
        $html = (string) $page->getContent();
        $page->assertSeeInOrder(['Someone changed this since you opened it.', 'data-testid="othersSaved">'.SeveralCallSave::SOME_SAVED_STALE.'</div>'], false);
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::TAG_TWO).'">', $html, 'The form carries the tag of the plan as it now stands.');
        $this->assertMatchesRegularExpression('#value="'.self::id('wood').'" checked#', $html, 'The areas are drawn as they now stand.');
        $this->assertDoesNotMatchRegularExpression('#value="'.self::id('laser').'" checked#', $html, 'What was typed against the old version is not drawn.');
        $this->assertStringNotContainsString('value="12:00"', $html);
    }

    public function test_a_new_plans_areas_are_drawn_disabled_for_who_may_not_see_areas_and_never_sent(): void
    {
        $this->holding(PermissionKey::MoneyPlanManage);
        $this->api->answer('POST', '/api/v1/plans', 201, self::plan(self::PLAN));

        $html = (string) $this->get('/admin/plans/new')->assertOk()->getContent();
        $form = self::fieldsOf($html);
        $this->post('/admin/plans', [...$form, 'name' => 'Plan A', 'price' => ['amount' => '25', 'currency' => 'USD'], 'term' => 'monthly', 'gracePeriodDays' => '14', 'drawnAreas' => '', 'areaIds' => [self::id('laser')]])
            ->assertRedirect(self::PAGE);

        $group = self::element($html, 'fieldset[data-testid="planAreasGroup"]');
        $this->assertTrue($group->hasAttribute('disabled'));
        $this->assertStringContainsString(NoPermission::WORDS, (string) $group->textContent);
        $this->assertSame(['POST /api/v1/plans'], $this->changes());
    }

    /**
     * The reviewer's five steps: the person opens the plan as $first; someone else changes it to $meanwhile;
     * the person mistypes the price, which the frontend refuses before sending anything; the form is drawn
     * again; the person corrects the price, renames the plan and saves again. The second press must go with
     * the tag the form was first drawn with, send nothing of the areas and hours the person did not touch, and
     * so be refused over the change made meanwhile.
     *
     * @param  array<string, mixed>  $first  The plan as the person opened it.
     * @param  array<string, mixed>  $meanwhile  The plan as someone else left it.
     * @return array<string, mixed> The form as it was drawn again.
     */
    private function pressAgainAfterAMistypedPrice(array $first, array $meanwhile): array
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MoneyPlanManage, PermissionKey::AccessAreaView);
        $this->scriptAreas();
        $this->api->answer('GET', self::PATH, 200, $first);
        $this->api->always('GET', self::PATH, 200, $meanwhile);
        $this->api->answer('PATCH', self::PATH, 412, self::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $form = self::fieldsOf((string) $this->get(self::PAGE)->assertOk()->getContent());

        $this->post(self::PAGE, [...$form, 'price' => ['amount' => 'abc', 'currency' => 'USD']])->assertRedirect(self::PAGE);
        $this->assertSame([], $this->changes(), 'The frontend refuses the price before sending anything.');
        $again = self::fieldsOf((string) $this->get(self::PAGE)->assertOk()->getContent());
        $this->post(self::PAGE, [...$again, 'name' => 'Renamed', 'price' => ['amount' => '25.00', 'currency' => 'USD']])->assertRedirect(self::PAGE);

        $this->assertSame(self::PLAN_TAG, $again['etag'], 'The form drawn again carries the tag it was sent with.');
        $this->assertSame(['PATCH '.self::PATH], $this->changes(), 'Nothing of the areas or the hours goes.');
        $this->assertSame([self::PLAN_TAG], $this->tags(), 'The second press goes with the first tag, so the change made meanwhile refuses it.');

        return $again;
    }

    /**
     * Script the plan's reads, and the areas its group Areas offers.
     *
     * @param  array<string, mixed>  $plan  The plan as the API answers it.
     */
    private function scriptPlan(array $plan): void
    {
        $this->api->always('GET', self::PATH, 200, $plan);
        $this->scriptAreas();
    }

    /**
     * Script the areas the person may see: a building with two shops in it, and two retired shops.
     */
    private function scriptAreas(): void
    {
        $this->api->always('GET', '/api/v1/areas', 200, self::page([
            PlaceScreensTest::area('building', 'Building'),
            PlaceScreensTest::area('wood', 'Wood shop', 'building'),
            PlaceScreensTest::area('laser', 'Glass shop', 'building'),
            ['retiredAt' => PlaceScreensTest::moment()] + PlaceScreensTest::area('old', 'Old shop'),
            ['retiredAt' => PlaceScreensTest::moment()] + PlaceScreensTest::area('gone', 'Gone shop'),
        ]));
    }

    /**
     * The plan's Edit as the page draws it for the sample plan, with no area and no hours.
     *
     * @return array<string, mixed>
     */
    private static function drawnForm(): array
    {
        return [
            'etag' => self::PLAN_TAG, 'name' => 'Sample plan', 'price' => ['amount' => '25.00', 'currency' => 'USD'], 'term' => 'monthly', 'peopleCovered' => '1',
            'gracePeriodDays' => '14', 'publicCanBuy' => '1', 'drawnAreas' => '', 'drawnHours' => '',
            'drawn' => ['name' => 'Sample plan', 'price' => ['amount' => '25.00', 'currency' => 'USD'], 'term' => 'monthly', 'peopleCovered' => '1', 'gracePeriodDays' => '14',
                'description' => '', 'needsApproval' => '0', 'publicCanBuy' => '1'],
        ];
    }

    /**
     * The changes sent to the API, each as its method and path, in order.
     *
     * @return list<string>
     */
    private function changes(): array
    {
        return array_values(array_map(static fn (array $call): string => $call['method'].' '.$call['path'],
            array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => $call['method'] !== 'GET')));
    }

    /**
     * The tag each change was sent with, in order.
     *
     * @return list<?string>
     */
    private function tags(): array
    {
        return array_values(array_map(static fn (array $call): ?string => $call['headers']['If-Match'] ?? null,
            array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => $call['method'] !== 'GET')));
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
     * What the plan's form drawn in a page sends as it stands: every field it holds that is not disabled,
     * a box only where ticked, a select's chosen option, a text area's text, read as the browser reads it.
     *
     * @param  string  $html  The page.
     * @return array<string, mixed>
     */
    private static function fieldsOf(string $html): array
    {
        $form = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('form[data-testid="planForm"]');
        self::assertNotNull($form, 'The page draws the form.');
        $pairs = [];
        foreach ($form->querySelectorAll('input, select, textarea') as $field) {
            $type = $field->getAttribute('type') ?? 'text';
            if (! $field->hasAttribute('name') || $field->hasAttribute('disabled') || $field->closest('fieldset[disabled]') !== null || $field->closest('template') !== null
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

    /**
     * A place's id, made from a word as the place answers of the tests make it.
     *
     * @param  string  $word  The word.
     */
    private static function id(string $word): string
    {
        return (string) PlaceScreensTest::area($word, '')['id'];
    }

    /**
     * An area as a plan's answer names it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @return array{id: string, etag: string, name: string}
     */
    private static function summary(string $word, string $name): array
    {
        return ['id' => self::id($word), 'etag' => '"r350b2c0d4deeb08ae6ca12a5fc98299c"', 'name' => $name];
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
}
