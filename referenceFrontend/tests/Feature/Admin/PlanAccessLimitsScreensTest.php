<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Memberships\ShowPlan;
use App\Services\SignIn\SessionSignInStore;
use App\Support\Kit\NoPermission;
use App\Support\Kit\Repeater;
use App\Support\SignIn\TokenGrant;
use Dom\Element;
use Dom\HTMLDocument;
use Tests\Support\CourseAnswers;
use Tests\Support\InPlace;

/**
 * A plan's page as its form, and its areas and hours (docs/design.md MEM-3, ACC-16, D317), with the client
 * faked: the page under the record head in three sections, Details, Areas and Hours, saved by the head's
 * Save in place, and the new plan's page with Create; every field and Save drawn disabled for a person who
 * may not change a plan, whose save posted anyway sends nothing. Areas is a tick for each area as their tree, a retired one the plan
 * grants ticked and marked; Hours a row for each period and one to add. Save sends the plan's fields, its
 * areas and its hours in one changePlan call, and New plan in one createPlan call, each group only where it
 * changed, with the tag the form was drawn with; a group the person may not change is drawn disabled with the
 * kit's sentence and never sent, and a group that did not arrive is not sent as cleared; a refusal changes
 * nothing and draws the form with what was typed and the refusal at its field; a refusal, the frontend's own
 * included, draws the form with the tag and the groups as they were sent, so a press again over a change made
 * meanwhile is refused. The old forms of their own are gone.
 */
final class PlanAccessLimitsScreensTest extends AdminTestCase
{
    private const string PLAN = 'PlanPlanPlanPlanPlan01';

    /** The page of the plan. */
    private const string PAGE = '/admin/plans/'.self::PLAN;

    /** The plan's page, which is its form. */
    private const string EDIT = self::PAGE;

    /** The plan in the API. */
    private const string PATH = '/api/v1/plans/'.self::PLAN;

    /** The version tag of a plan as {@see plan()} gives it. */
    private const string PLAN_TAG = '"r0024204e8560936eef9b5d4c5f915194"';

    /** The version tag of the plan after a save. */
    private const string TAG_ONE = '"r1111111111111111111111111111aaaa"';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // A plan's form lists the courses its first term may start after (MEM-24).
        $this->api->always('GET', '/api/v1/courses', 200, self::page([]));
    }

    public function test_the_plans_edit_draws_the_group_areas_as_the_tree_and_the_group_hours_as_rows_after_its_own_fields(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MembersPlanCreate, PermissionKey::MembersPlanEdit, PermissionKey::AccessAreaView);
        $this->scriptPlan(self::plan(self::PLAN, ['areas' => [self::summary('old', 'Old shop'), self::summary('wood', 'Wood shop')],
            'hours' => [self::period('monday', '09:00', '17:00'), self::period('tuesday', '09:00', '17:00')]]));

        $page = $this->get(self::EDIT)->assertOk();

        $form = (string) self::element((string) $page->getContent(), 'form[data-testid="planForm"]')->outerHTML;
        $this->assertInOrder($form, ['name="name"', '<legend class="visually-hidden">Areas</legend>', 'An area includes everything inside it. Leave every box empty to grant every area.',
            'A retired area that is unticked and saved can\'t be granted again.', 'Building', 'Glass shop', 'Wood shop', 'Old shop (retired)',
            '<legend class="visually-hidden">Hours</legend>', 'Use 24-hour time', 'Remove', '+ Add hours']);
        $this->assertMatchesRegularExpression('#<div class="d-flex align-items-center gap-2 mh-inside-1">\s*<label class="form-check mb-0">\s*<input class="form-check-input" type="checkbox" name="areaIds\[\]" value="'.self::id('wood').'" checked#', $form, 'An area is stepped in under the area it is inside, ticked where the plan grants it.');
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
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MembersPlanCreate, PermissionKey::MembersPlanEdit, PermissionKey::AccessAreaView);
        $this->scriptPlan(self::plan(self::PLAN, ['areas' => [self::summary('laser', 'Glass shop'), self::summary('wood', 'Wood shop')], 'hours' => [self::period('monday', '09:00', '17:00')]]));
        $form = self::fieldsOf((string) $this->get(self::EDIT)->assertOk()->getContent());
        $ticked = is_array($form['areaIds'] ?? null) ? $form['areaIds'] : [];

        $this->patch(self::PAGE, $form)->assertSessionHas('admin.done', 'Nothing changed');
        $this->patch(self::PAGE, [...$form, 'areaIds' => array_reverse($ticked)])->assertSessionHas('admin.done', 'Nothing changed');

        $this->assertCount(2, $ticked);
        $this->assertSame([], $this->changes());
    }

    public function test_only_the_group_that_changed_is_sent_with_the_tag_the_form_was_drawn_with(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MembersPlanCreate, PermissionKey::MembersPlanEdit, PermissionKey::AccessAreaView);
        $this->scriptPlan(self::plan(self::PLAN, ['hours' => [self::period('monday', '09:00', '17:00')]]));
        $this->api->respond('PATCH', self::PATH, 200, self::plan(self::PLAN, ['etag' => self::TAG_ONE]));
        $form = self::fieldsOf((string) $this->get(self::EDIT)->assertOk()->getContent());

        $this->patch(self::PAGE, [...$form, 'hours' => [0 => self::period('monday', '09:00', '17:00'), 2 => self::period('saturday', ' 10:00', '24:00')]])
            ->assertRedirect(self::PAGE)->assertSessionHas('admin.done', 'Plan saved');

        $this->assertSame(['PATCH '.self::PATH], $this->changes());
        $this->assertSame([self::PLAN_TAG], $this->tags());
        $this->assertSame(['hours' => [self::period('monday', '09:00', '17:00'), self::period('saturday', '10:00', '24:00')]], $this->api->callsTo('PATCH', self::PATH)[0]['body']);
    }

    public function test_a_save_sends_the_plans_fields_its_areas_and_its_hours_in_one_call_with_the_tag_the_form_was_drawn_with(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MembersPlanCreate, PermissionKey::MembersPlanEdit, PermissionKey::AccessAreaView);
        $this->scriptPlan(self::plan(self::PLAN, ['areas' => [self::summary('wood', 'Wood shop')]]));
        $this->api->respond('PATCH', self::PATH, 200, self::plan(self::PLAN, ['etag' => self::TAG_ONE, 'name' => 'Renamed']));
        $form = self::fieldsOf((string) $this->get(self::EDIT)->assertOk()->getContent());

        $this->patch(self::PAGE, [...$form, 'name' => 'Renamed', 'areaIds' => [self::id('laser')], 'hours' => [0 => self::period('sunday', '12:00', '18:00')]])
            ->assertRedirect(self::PAGE)->assertSessionHas('admin.done', 'Plan saved');

        $this->assertSame(['PATCH '.self::PATH], $this->changes());
        $this->assertSame([self::PLAN_TAG], $this->tags());
        $this->assertSame(['name' => 'Renamed', 'areaIds' => [self::id('laser')], 'hours' => [self::period('sunday', '12:00', '18:00')]], $this->api->callsTo('PATCH', self::PATH)[0]['body']);
    }

    public function test_the_course_a_first_term_starts_after_is_chosen_from_the_courses_with_none_first_and_sent_only_when_it_changed(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MembersPlanCreate, PermissionKey::MembersPlanEdit, PermissionKey::AccessAreaView, PermissionKey::EventsCourseView);
        $course = ['id' => self::id('orientation'), 'etag' => CourseAnswers::ETAG, 'name' => 'Sample orientation'];
        $this->scriptPlan(self::plan(self::PLAN, ['firstTermStartsAfterCourse' => $course]));
        $this->api->always('GET', '/api/v1/courses', 200, self::page([CourseAnswers::course('orientation', ['name' => 'Sample orientation']), CourseAnswers::course('safety', ['name' => 'Safety class one'])]));
        $this->api->respond('PATCH', self::PATH, 200, self::plan(self::PLAN, ['etag' => self::TAG_ONE]));
        $html = (string) $this->get(self::EDIT)->assertOk()->getContent();
        $this->assertInOrder($html, ['<label', 'First term starts after', '<option value="">None</option>', '<option value="'.self::id('orientation').'" selected', 'Safety class one',
            'A new member&#039;s membership, and the day they are paid through, start on the day they complete this course. Until then their membership is pending: they take classes and events as a member, and nothing more is charged.', 'If they have not completed it within 60 days, the term starts then.']);
        $form = self::fieldsOf($html);

        $this->patch(self::PAGE, $form)->assertSessionHas('admin.done', 'Nothing changed');
        $this->patch(self::PAGE, [...$form, 'firstTermStartsAfterCourseId' => ''])->assertRedirect(self::PAGE)->assertSessionHas('admin.done', 'Plan saved');

        $this->assertSame(['firstTermStartsAfterCourseId' => null], $this->api->callsTo('PATCH', self::PATH)[0]['body'], 'None sends none, and nothing else changed.');
    }

    public function test_no_area_ticked_where_some_were_granted_sends_an_empty_list(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MembersPlanCreate, PermissionKey::MembersPlanEdit, PermissionKey::AccessAreaView);
        $this->scriptPlan(self::plan(self::PLAN, ['areas' => [self::summary('wood', 'Wood shop')]]));
        $this->api->respond('PATCH', self::PATH, 200, self::plan(self::PLAN, ['etag' => self::TAG_ONE]));
        $form = self::fieldsOf((string) $this->get(self::EDIT)->assertOk()->getContent());
        unset($form['areaIds']);

        $this->patch(self::PAGE, $form)->assertRedirect(self::PAGE);

        $this->assertSame(['areaIds' => []], $this->api->callsTo('PATCH', self::PATH)[0]['body']);
    }

    public function test_a_group_that_did_not_arrive_is_not_sent_as_cleared(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MembersPlanCreate, PermissionKey::MembersPlanEdit, PermissionKey::AccessAreaView);
        $this->scriptPlan(self::plan(self::PLAN, ['areas' => [self::summary('wood', 'Wood shop')], 'hours' => [self::period('monday', '09:00', '17:00')]]));
        $this->api->respond('PATCH', self::PATH, 200, self::plan(self::PLAN, ['etag' => self::TAG_ONE, 'name' => 'Renamed']));
        $form = self::fieldsOf((string) $this->get(self::EDIT)->assertOk()->getContent());
        unset($form['areaIds'], $form['drawnAreas'], $form['hours'], $form['drawnHours']);

        $this->patch(self::PAGE, [...$form, 'name' => 'Renamed'])->assertRedirect(self::PAGE);

        $this->assertSame(['name' => 'Renamed'], $this->api->callsTo('PATCH', self::PATH)[0]['body'], 'Neither the areas nor the hours go.');
    }

    public function test_hours_refused_change_nothing_and_draw_the_form_with_what_was_typed_and_the_refusal_beside_its_row(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MembersPlanCreate, PermissionKey::MembersPlanEdit, PermissionKey::AccessAreaView);
        $this->scriptPlan(self::plan(self::PLAN));
        $form = self::fieldsOf((string) $this->get(self::EDIT)->assertOk()->getContent());
        $this->api->respond('PATCH', self::PATH, 400, self::refusal('invalidArgument', 'A period has to close after it opens.', ['hours.1.closes' => 'Give a time after it opens.']));

        $this->patch(self::PAGE, [...$form, 'name' => 'Renamed', 'areaIds' => [self::id('wood')], 'hours' => [
            0 => self::period('monday', '', ''),
            1 => self::period('monday', '09:00', '17:00'),
            2 => self::period('friday', '18:00', '07:00'),
        ]])->assertRedirect(self::EDIT);

        $this->assertSame(['PATCH '.self::PATH], $this->changes(), 'One call.');
        $this->assertSame(['name' => 'Renamed', 'areaIds' => [self::id('wood')], 'hours' => [self::period('monday', '09:00', '17:00'), self::period('friday', '18:00', '07:00')]], $this->api->callsTo('PATCH', self::PATH)[0]['body']);
        $page = $this->get(self::EDIT)->assertOk();
        $html = (string) $page->getContent();
        $page->assertSeeInOrder(['A period has to close after it opens.', 'value="Renamed"'], false);
        $page->assertDontSee('data-testid="othersSaved"', false);
        $this->assertStringContainsString('name="hours[2][closes]" value="07:00"', $html, 'What was typed is kept.');
        $this->assertMatchesRegularExpression('#name="hours\[2\]\[closes\]" value="07:00".*?data-testid="hoursRowFault">Give a time after it opens.</div>#s', $html, 'The refusal is drawn beside the row it came from, the third on the form.');
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::PLAN_TAG).'">', $html, 'The form carries the tag it was sent with.');
        $this->assertMatchesRegularExpression('#value="'.self::id('wood').'" checked#', $html, 'What was ticked is kept.');
    }

    public function test_areas_refused_keep_what_was_ticked_and_the_hours_typed(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MembersPlanCreate, PermissionKey::MembersPlanEdit, PermissionKey::AccessAreaView);
        $this->scriptPlan(self::plan(self::PLAN));
        $form = self::fieldsOf((string) $this->get(self::EDIT)->assertOk()->getContent());
        $this->api->respond('PATCH', self::PATH, 422, self::refusal('unknownReference', 'One of the areas is not one you can choose.', ['areaIds.1' => 'This area is not one you can choose.']));

        $this->patch(self::PAGE, [...$form, 'name' => 'Renamed', 'areaIds' => [self::id('laser'), self::id('wood')], 'hours' => [0 => self::period('sunday', '12:00', '18:00')]])
            ->assertRedirect(self::EDIT);

        $this->assertSame(['PATCH '.self::PATH], $this->changes());
        $html = (string) $this->get(self::EDIT)->assertOk()->assertDontSee('data-testid="othersSaved"', false)->getContent();
        $this->assertMatchesRegularExpression('#value="'.self::id('laser').'" checked#', $html, 'What was ticked is kept.');
        $this->assertMatchesRegularExpression('#value="'.self::id('wood').'" checked data-testid="planArea">\s*<span class="form-check-label">Wood shop</span>\s*</label>(?:\s*<a[^>]*>Open</a>)?\s*</div>\s*<div class="invalid-feedback d-block" data-testid="planAreaFault">This area is not one you can choose.</div>#', $html, 'It is drawn beside the tick it names.');
        $this->assertStringContainsString('name="hours[0][opens]" value="12:00"', $html, 'The hours are kept as typed.');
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
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MembersPlanCreate, PermissionKey::MembersPlanEdit);
        $this->scriptPlan(self::plan(self::PLAN, ['areas' => [self::summary('wood', 'Wood shop')]]));
        $this->api->respond('PATCH', self::PATH, 200, self::plan(self::PLAN, ['etag' => self::TAG_ONE]));

        $html = (string) $this->get(self::EDIT)->assertOk()->getContent();
        $form = self::fieldsOf($html);
        $this->patch(self::PAGE, [...$form, 'name' => 'Renamed', 'drawnAreas' => self::id('wood'), 'areaIds' => [self::id('laser')]])->assertRedirect(self::PAGE);

        $group = self::element($html, 'fieldset[data-testid="planAreasGroup"]');
        $this->assertTrue($group->hasAttribute('disabled'));
        $this->assertStringContainsString(NoPermission::WORDS, (string) $group->textContent);
        $this->assertMatchesRegularExpression('#value="'.self::id('wood').'" checked#', (string) $group->outerHTML, 'What the plan grants is drawn, unchanged.');
        $this->assertArrayNotHasKey('drawnAreas', $form, 'The browser sends nothing of a disabled group.');
        $this->assertFalse(self::element($html, 'fieldset[data-testid="planHoursGroup"]')->hasAttribute('disabled'));
        $this->assertStringNotContainsString('/admin/areas/'.self::id('wood'), $html, 'The area\'s name carries no link.');
        $this->assertSame(['PATCH '.self::PATH], $this->changes());
        $this->assertSame(['name' => 'Renamed'], $this->api->callsTo('PATCH', self::PATH)[0]['body'], 'The areas are never sent, even where they arrive.');
    }

    public function test_every_field_and_save_are_drawn_disabled_for_who_may_not_change_a_plan_and_a_save_posted_anyway_sends_nothing(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::AccessAreaView);
        $this->scriptPlan(self::plan(self::PLAN));

        $page = $this->get(self::PAGE)->assertOk();

        self::assertControlDisabled($page, 'save');
        $html = (string) $page->getContent();
        $this->assertTrue(self::element($html, 'fieldset[data-testid="planFields"]')->hasAttribute('disabled'), 'Every field is drawn disabled.');
        $this->assertStringContainsString('data-testid="planNoPermission">'.NoPermission::WORDS, $html);
        $this->assertStringNotContainsString('/edit"', $html);
        $this->patch(self::PAGE, [...self::drawnForm(), 'name' => 'Renamed'])->assertRedirect(self::PAGE)
            ->assertSessionHas('admin.refusal.message', NoPermission::WORDS);
        $this->assertSame([], $this->changes(), 'Nothing is sent.');
    }

    public function test_the_page_is_the_plans_form_under_the_head_in_three_sections_with_save_and_no_edit(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MembersPlanCreate, PermissionKey::MembersPlanEdit, PermissionKey::AccessAreaView);
        $this->scriptPlan(self::plan(self::PLAN));
        $this->api->respond('GET', self::PATH.'/neighbors', 200, [
            'etag' => '"rf3bc321ade091197facebffa883f5a44"',
            'previous' => ['id' => 'PlanPlanPlanPlanPlan00', 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => 'Day pass'],
            'next' => ['id' => 'PlanPlanPlanPlanPlan02', 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => 'Family'],
            'place' => 2, 'totalSize' => 3, 'totalSizeIsMore' => false, 'inList' => true,
        ]);

        $html = (string) $this->get(self::PAGE.'?from=%2Fadmin%2Fplans')->assertOk()->getContent();

        $head = InPlace::part($html, 'planHead');
        $this->assertStringContainsString('2 of 3', $head, 'The head steps through the list of plans.');
        $this->assertStringContainsString('href="'.url('/admin/plans/PlanPlanPlanPlanPlan02').'?from=%2Fadmin%2Fplans"', $head);
        $this->assertStringContainsString('data-mh-record-form="'.ShowPlan::FORM_ID.'"', $head);
        $this->assertInOrder($head, ['href="#planDetailsSection"', 'href="#planAreasSection"', 'href="#planHoursSection"']);
        $this->assertMatchesRegularExpression('#form="'.ShowPlan::FORM_ID.'"[^>]*data-testid="save"[^>]*>Save</button>#', $head);
        $form = (string) self::element($html, 'form[data-testid="planForm"]')->outerHTML;
        $this->assertStringContainsString('action="'.url(self::PAGE).'?from=%2Fadmin%2Fplans"', $form, 'A save keeps the list the page was opened from.');
        $this->assertStringContainsString('name="_method" value="PATCH"', $form);
        $this->assertStringContainsString('data-mh-target="'.ShowPlan::DETAILS.'"', $form);
        $this->assertStringNotContainsString('editPlan', $html);
        $this->assertStringNotContainsString('data-mh-modal-body', $html);
        $this->get(self::PAGE.'/edit')->assertNotFound();
    }

    public function test_a_save_in_place_redraws_the_head_and_the_form_with_the_new_tag(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MembersPlanCreate, PermissionKey::MembersPlanEdit, PermissionKey::AccessAreaView);
        $after = self::plan(self::PLAN, ['etag' => self::TAG_ONE, 'hours' => [self::period('saturday', '10:00', '24:00')]]);
        $this->api->respond('PATCH', self::PATH, 200, $after);
        $this->scriptPlan($after);
        $form = [...self::drawnForm(), 'hours' => [0 => self::period('saturday', '10:00', '24:00')]];

        $this->call('PATCH', self::PAGE, $form, [], [], InPlace::pressed(ShowPlan::DETAILS, url(self::PAGE)))->assertNoContent();

        $redrawn = (string) $this->get(self::PAGE, InPlace::read(ShowPlan::DETAILS))->assertOk()->getContent();
        $parts = InPlace::parts($redrawn, ShowPlan::DETAILS);
        $this->assertStringContainsString('name="hours[0][dayOfWeek]"', $parts[ShowPlan::FORM_PART]);
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::TAG_ONE).'">', $parts[ShowPlan::FORM_PART], 'The form is drawn again with the new tag.');
        $this->assertStringContainsString('data-mh-notice data-testid="done">Plan saved</div>', $redrawn);
    }

    public function test_add_hours_with_script_off_saves_nothing_and_draws_the_form_with_one_row_more(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MembersPlanCreate, PermissionKey::MembersPlanEdit, PermissionKey::AccessAreaView);
        $this->scriptPlan(self::plan(self::PLAN));

        $this->patch(self::PAGE, [...self::drawnForm(), 'hours' => [0 => self::period('monday', '09:00', '17:00')], Repeater::FIELD => 'add hours'])->assertRedirect(self::EDIT);

        $html = (string) $this->get(self::EDIT)->assertOk()->getContent();
        $this->assertSame([], $this->changes());
        $this->assertStringContainsString('name="hours[0][opens]" value="09:00"', $html);
        $this->assertStringContainsString('name="hours[1][opens]" value=""', $html);
    }

    public function test_the_old_forms_of_areas_and_hours_are_gone(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MembersPlanCreate, PermissionKey::MembersPlanEdit, PermissionKey::AccessAreaView);

        $this->get(self::PAGE.'/areas/edit')->assertNotFound();
        $this->get(self::PAGE.'/hours/edit')->assertNotFound();
        $this->assertContains($this->put(self::PAGE.'/areas', ['areaIds' => [], 'etag' => self::PLAN_TAG])->getStatusCode(), [404, 405], 'Nothing takes the areas alone.');
        $this->assertContains($this->put(self::PAGE.'/hours', ['hours' => [], 'etag' => self::PLAN_TAG])->getStatusCode(), [404, 405], 'Nothing takes the hours alone.');
        $this->assertSame([], $this->changes());
    }

    public function test_a_new_plan_offers_both_groups_and_is_made_with_its_areas_and_hours_in_one_call(): void
    {
        $this->holding(PermissionKey::MembersPlanCreate, PermissionKey::MembersPlanEdit, PermissionKey::AccessAreaView);
        $this->scriptAreas();
        $this->api->respond('POST', '/api/v1/plans', 201, self::plan(self::PLAN));

        $html = (string) $this->get('/admin/plans/new')->assertOk()->getContent();
        $this->assertInOrder($html, ['data-testid="save">Create</button>', 'name="name"', '<legend class="visually-hidden">Areas</legend>', 'Glass shop', '<legend class="visually-hidden">Hours</legend>', '+ Add hours']);
        $this->assertStringContainsString('data-mh-page', (string) self::element($html, 'form[data-testid="planForm"]')->outerHTML, 'The new plan\'s form is sent as a page.');
        $form = self::fieldsOf($html);
        $this->post('/admin/plans', [...$form, 'name' => 'Plan A', 'price' => ['amount' => '25', 'currency' => 'USD'], 'term' => 'monthly', 'gracePeriodDays' => '14', 'idempotencyKey' => str_repeat('ab', 16),
            'areaIds' => [self::id('laser')], 'hours' => [0 => self::period('monday', '09:00', '17:00')]])
            ->assertRedirect(self::PAGE)->assertSessionMissing('admin.done');

        $this->assertSame(['POST /api/v1/plans'], $this->changes());
        $body = $this->api->callsTo('POST', '/api/v1/plans')[0]['body'];
        $this->assertSame([[self::id('laser')], [self::period('monday', '09:00', '17:00')]], [$body['areaIds'] ?? null, $body['hours'] ?? null]);
    }

    public function test_a_new_plan_with_no_area_ticked_and_no_hours_sends_neither(): void
    {
        $this->holding(PermissionKey::MembersPlanCreate, PermissionKey::MembersPlanEdit, PermissionKey::AccessAreaView);
        $this->scriptAreas();
        $this->api->respond('POST', '/api/v1/plans', 201, self::plan(self::PLAN));
        $form = self::fieldsOf((string) $this->get('/admin/plans/new')->assertOk()->getContent());

        $this->post('/admin/plans', [...$form, 'name' => 'Plan A', 'price' => ['amount' => '25', 'currency' => 'USD'], 'term' => 'monthly', 'gracePeriodDays' => '14'])->assertRedirect(self::PAGE);

        $this->assertSame(['POST /api/v1/plans'], $this->changes());
        $body = $this->api->callsTo('POST', '/api/v1/plans')[0]['body'];
        $this->assertIsArray($body);
        $this->assertArrayNotHasKey('areaIds', $body);
        $this->assertArrayNotHasKey('hours', $body);
    }

    public function test_hours_refused_make_no_plan_and_draw_the_new_plans_form_with_what_was_typed(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MembersPlanCreate, PermissionKey::MembersPlanEdit, PermissionKey::AccessAreaView);
        $this->scriptAreas();
        $this->api->respond('POST', '/api/v1/plans', 400, self::refusal('invalidArgument', 'A period has to close after it opens.', ['hours.0.closes' => 'Give a time after it opens.']));
        $form = self::fieldsOf((string) $this->get('/admin/plans/new')->assertOk()->getContent());

        $this->post('/admin/plans', [...$form, 'name' => 'Plan A', 'price' => ['amount' => '25', 'currency' => 'USD'], 'term' => 'monthly', 'gracePeriodDays' => '14',
            'hours' => [0 => self::period('monday', '', ''), 1 => self::period('friday', '18:00', '07:00')]])->assertRedirect('http://localhost/admin/plans/new');

        $this->assertSame(['POST /api/v1/plans'], $this->changes());
        $page = $this->get('/admin/plans/new')->assertOk();
        $page->assertSeeInOrder(['A period has to close after it opens.', 'value="Plan A"'], false)->assertDontSee('The plan was created.');
        $this->assertMatchesRegularExpression('#name="hours\[1\]\[closes\]" value="07:00".*?data-testid="hoursRowFault">Give a time after it opens.</div>#s', (string) $page->getContent(), 'The refusal is drawn beside the row it came from.');
    }

    public function test_areas_refused_make_no_plan_keep_what_was_typed_and_the_second_press_makes_it(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MembersPlanCreate, PermissionKey::MembersPlanEdit, PermissionKey::AccessAreaView);
        $this->scriptAreas();
        $this->api->respond('POST', '/api/v1/plans', 422, self::refusal('unknownReference', 'One of the areas is not one you can choose.', ['areaIds.0' => 'This area is not one you can choose.']));
        $this->api->respond('POST', '/api/v1/plans', 201, self::plan(self::PLAN, ['name' => 'Plan A']));
        $form = self::fieldsOf((string) $this->get('/admin/plans/new')->assertOk()->getContent());

        $this->post('/admin/plans', [...$form, 'name' => 'Plan A', 'price' => ['amount' => '25', 'currency' => 'USD'], 'term' => 'monthly', 'gracePeriodDays' => '14',
            'areaIds' => [self::id('laser')], 'hours' => [0 => self::period('monday', '09:00', '17:00')]])->assertRedirect('http://localhost/admin/plans/new');
        $page = $this->get('/admin/plans/new')->assertOk();
        $html = (string) $page->getContent();
        $page->assertSee('One of the areas is not one you can choose.')->assertDontSee('The plan was created.');
        $this->assertMatchesRegularExpression('#value="'.self::id('laser').'" checked#', $html, 'What was ticked is kept.');
        $this->assertStringContainsString('name="hours[0][opens]" value="09:00"', $html, 'The hours are kept as typed.');
        $this->post('/admin/plans', [...self::fieldsOf($html), 'areaIds' => [self::id('wood')]])->assertRedirect(self::PAGE)->assertSessionMissing('admin.done');

        $this->assertSame(['POST /api/v1/plans', 'POST /api/v1/plans'], $this->changes(), 'Only createPlan is called.');
        $calls = $this->api->callsTo('POST', '/api/v1/plans');
        $this->assertSame([self::id('wood')], $calls[1]['body']['areaIds'] ?? null);
    }

    public function test_a_new_plan_pressed_again_with_the_same_key_says_it_was_created(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MembersPlanCreate, PermissionKey::MembersPlanEdit, PermissionKey::AccessAreaView);
        $this->scriptAreas();
        $made = self::plan(self::PLAN, ['name' => 'Plan A', 'areas' => [self::summary('laser', 'Glass shop')]]);
        $this->api->respond('POST', '/api/v1/plans', 201, $made);
        $this->api->respond('POST', '/api/v1/plans', 201, $made);
        $this->api->always('GET', self::PATH, 200, $made);
        $form = self::fieldsOf((string) $this->get('/admin/plans/new')->assertOk()->getContent());
        $typed = [...$form, 'name' => 'Plan A', 'price' => ['amount' => '25', 'currency' => 'USD'], 'term' => 'monthly', 'gracePeriodDays' => '14', 'areaIds' => [self::id('laser')]];

        $this->post('/admin/plans', $typed)->assertRedirect(self::PAGE)->assertSessionMissing('admin.done');
        $this->post('/admin/plans', $typed)->assertRedirect(self::PAGE)->assertSessionMissing('admin.done');

        $this->get(self::EDIT)->assertOk()->assertDontSee('Someone changed this since you opened it.');
        $this->assertSame(['POST /api/v1/plans', 'POST /api/v1/plans'], $this->changes());
        $keys = array_map(static fn (array $call): ?string => $call['headers']['Idempotency-Key'] ?? null, $this->api->callsTo('POST', '/api/v1/plans'));
        $this->assertSame([$form['idempotencyKey'], $form['idempotencyKey']], $keys, 'Both presses carry the one key, so the server makes one plan.');
    }

    public function test_hours_rows_in_another_order_are_no_change(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MembersPlanCreate, PermissionKey::MembersPlanEdit, PermissionKey::AccessAreaView);
        $this->scriptPlan(self::plan(self::PLAN, ['hours' => [self::period('monday', '09:00', '17:00'), self::period('friday', '18:00', '24:00')]]));
        $form = self::fieldsOf((string) $this->get(self::EDIT)->assertOk()->getContent());

        $this->patch(self::PAGE, [...$form, 'hours' => [0 => self::period('friday', '18:00', '24:00'), 1 => self::period('monday', '09:00', '17:00'), 2 => self::period('monday', '', '')]])
            ->assertSessionHas('admin.done', 'Nothing changed');

        $this->assertSame([], $this->changes());
    }

    public function test_a_stale_refusal_changes_nothing_and_says_someone_changed_the_plan(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MembersPlanCreate, PermissionKey::MembersPlanEdit, PermissionKey::AccessAreaView);
        $this->scriptPlan(self::plan(self::PLAN));
        $form = self::fieldsOf((string) $this->get(self::EDIT)->assertOk()->getContent());
        $this->api->respond('PATCH', self::PATH, 412, self::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));

        $this->patch(self::PAGE, [...$form, 'name' => 'Renamed', 'areaIds' => [self::id('laser')], 'hours' => [0 => self::period('sunday', '12:00', '18:00')]])->assertRedirect(self::EDIT);

        $this->assertSame(['PATCH '.self::PATH], $this->changes(), 'One call.');
        $this->get(self::EDIT)->assertOk()->assertSee('Someone changed this since you opened it.')->assertDontSee('data-testid="othersSaved"', false);
    }

    public function test_a_new_plans_areas_are_drawn_disabled_for_who_may_not_see_areas_and_never_sent(): void
    {
        $this->holding(PermissionKey::MembersPlanCreate, PermissionKey::MembersPlanEdit);
        $this->api->respond('POST', '/api/v1/plans', 201, self::plan(self::PLAN));

        $html = (string) $this->get('/admin/plans/new')->assertOk()->getContent();
        $form = self::fieldsOf($html);
        $this->post('/admin/plans', [...$form, 'name' => 'Plan A', 'price' => ['amount' => '25', 'currency' => 'USD'], 'term' => 'monthly', 'gracePeriodDays' => '14', 'drawnAreas' => '', 'areaIds' => [self::id('laser')]])
            ->assertRedirect(self::PAGE);

        $group = self::element($html, 'fieldset[data-testid="planAreasGroup"]');
        $this->assertTrue($group->hasAttribute('disabled'));
        $this->assertStringContainsString(NoPermission::WORDS, (string) $group->textContent);
        $this->assertSame(['POST /api/v1/plans'], $this->changes());
        $body = $this->api->callsTo('POST', '/api/v1/plans')[0]['body'];
        $this->assertIsArray($body);
        $this->assertArrayNotHasKey('areaIds', $body, 'The areas are never sent, even where they arrive.');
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
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MembersPlanCreate, PermissionKey::MembersPlanEdit, PermissionKey::AccessAreaView);
        $this->scriptAreas();
        $this->api->respond('GET', self::PATH, 200, $first);
        $this->api->always('GET', self::PATH, 200, $meanwhile);
        $this->api->respond('PATCH', self::PATH, 412, self::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $form = self::fieldsOf((string) $this->get(self::EDIT)->assertOk()->getContent());

        $this->patch(self::PAGE, [...$form, 'price' => ['amount' => 'abc', 'currency' => 'USD']])->assertRedirect(self::EDIT);
        $this->assertSame([], $this->changes(), 'The frontend refuses the price before sending anything.');
        $again = self::fieldsOf((string) $this->get(self::EDIT)->assertOk()->getContent());
        $this->patch(self::PAGE, [...$again, 'name' => 'Renamed', 'price' => ['amount' => '25.00', 'currency' => 'USD']])->assertRedirect(self::EDIT);

        $this->assertSame(self::PLAN_TAG, $again['etag'], 'The form drawn again carries the tag it was sent with.');
        $this->assertSame(['PATCH '.self::PATH], $this->changes(), 'Nothing of the areas or the hours goes.');
        $this->assertSame([self::PLAN_TAG], $this->tags(), 'The second press goes with the first tag, so the change made meanwhile refuses it.');

        return $again;
    }

    public function test_each_area_offered_is_followed_by_open_a_link_to_its_page_outside_its_label_for_who_may_read_areas(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MembersPlanCreate, PermissionKey::MembersPlanEdit, PermissionKey::AccessAreaView);
        $this->scriptPlan(self::plan(self::PLAN, ['areas' => [self::summary('wood', 'Wood shop')]]));

        $group = (string) self::element((string) $this->get(self::PAGE)->assertOk()->getContent(), 'fieldset[data-testid="planAreasGroup"]')->outerHTML;

        $this->assertMatchesRegularExpression('#</label>\s*<a class="btn btn-link btn-sm" href="http://localhost/admin/areas/'.self::id('wood').'"[^>]*aria-label="Open Wood shop"[^>]*data-testid="planAreaOpen"\s*>Open</a>#', $group, 'Open stands after the label, never inside it, and names the area to a screen reader.');
    }

    public function test_open_is_drawn_disabled_for_who_may_not_read_areas(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MembersPlanEdit);
        $this->scriptPlan(self::plan(self::PLAN, ['areas' => [self::summary('wood', 'Wood shop')]]));

        $page = $this->get(self::PAGE)->assertOk();

        $page->assertSee('Wood shop');
        self::assertControlDisabled($page, 'planAreaOpen');
    }

    public function test_where_the_token_cannot_be_read_at_save_the_ticks_typed_are_sent_and_the_server_decides(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->always('GET', '/api/v1/tokens/current', 503, self::refusal('unavailable', 'Try again in a moment.'));
        $this->api->respond('PATCH', self::PATH, 200, self::plan(self::PLAN, ['areas' => [self::summary('wood', 'Wood shop')]]));

        $this->patch(self::PAGE, [...self::drawnForm(), 'areaIds' => [self::id('wood')]])->assertRedirect(self::PAGE);

        $this->assertSame(['areaIds' => [self::id('wood')]], $this->api->callsTo('PATCH', self::PATH)[0]['body'], 'Nothing is known of the person\'s permissions, so what was ticked is sent.');
    }

    public function test_a_refused_list_of_areas_costs_the_group_areas_alone_and_its_save_sends_no_areas(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MembersPlanCreate, PermissionKey::MembersPlanEdit, PermissionKey::AccessAreaView);
        $this->api->always('GET', self::PATH, 200, self::plan(self::PLAN, ['areas' => [self::summary('wood', 'Wood shop')]]));
        $this->api->always('GET', '/api/v1/areas', 503, self::refusal('unavailable', 'The areas can\'t be read right now.'));
        $this->api->respond('PATCH', self::PATH, 200, self::plan(self::PLAN, ['name' => 'Renamed']));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $group = self::element($html, 'fieldset[data-testid="planAreasGroup"]');
        $form = self::fieldsOf($html);
        $this->patch(self::PAGE, [...$form, 'name' => 'Renamed'])->assertRedirect(self::PAGE);

        $this->assertTrue($group->hasAttribute('disabled'), 'The group is closed.');
        $this->assertStringContainsString('data-testid="planAreasRefused"', (string) $group->outerHTML);
        $this->assertStringContainsString('Wood shop', (string) $group->outerHTML, 'It still shows the areas the plan grants.');
        $this->assertFalse(self::element($html, 'fieldset[data-testid="planFields"]')->hasAttribute('disabled'), 'The rest of the page draws and stays open.');
        $this->assertArrayNotHasKey('drawnAreas', $form, 'A closed group sends nothing.');
        $this->assertSame(['name' => 'Renamed'], $this->api->callsTo('PATCH', self::PATH)[0]['body'], 'The save sends no areas it could not draw.');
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
     * Script the areas the person may see: a building with two shops in it, as the list gives them, and two
     * retired shops, as the list of the retired ones gives them where it is asked.
     */
    private function scriptAreas(): void
    {
        $this->api->respondTo('GET', '/api/v1/areas', ['retired' => 'true', 'limit' => '200'], 200, self::page([
            ['retiredAt' => PlaceScreensTest::moment()] + PlaceScreensTest::area('old', 'Old shop'),
            ['retiredAt' => PlaceScreensTest::moment()] + PlaceScreensTest::area('gone', 'Gone shop'),
        ]));
        $this->api->always('GET', '/api/v1/areas', 200, self::page([
            PlaceScreensTest::area('building', 'Building'),
            PlaceScreensTest::area('wood', 'Wood shop', 'building'),
            PlaceScreensTest::area('laser', 'Glass shop', 'building'),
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
