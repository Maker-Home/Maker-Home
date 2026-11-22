<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Memberships\ShowPlan;
use App\Http\Middleware\AnswerModal;
use Tests\Support\InPlace;

/**
 * The Areas card and the Hours card of a plan's page (docs/design.md MEM-3, ACC-16), with the client
 * faked: "Every area" and "Every hour" where the plan names none, and otherwise the areas by name, each a
 * link to its page, and one row for each period in words; Edit areas, a modal of a tick for each area as
 * their tree, a retired one the plan grants ticked and marked, whose save sends the ids ticked with the
 * plan's tag and redraws the card and the plan's form in place; Edit hours, a modal of a row for each
 * period and one to add, whose save sends the rows left whole and redraws the card; a refusal drawn
 * beside the row or the tick it names, with what was typed kept; a save over another's change drawn again
 * in place with the values as they now stand; and each Edit drawn disabled for want of its permission.
 */
final class PlanAccessLimitsScreensTest extends AdminTestCase
{
    private const string PLAN = 'PlanPlanPlanPlanPlan01';

    /** The version tag of a plan as {@see plan()} gives it. */
    private const string PLAN_TAG = '"r0024204e8560936eef9b5d4c5f915194"';

    /** The version tag of the plan after someone else changed it. */
    private const string NEWER = '"r0000000000000000000000000000beef"';

    public function test_the_areas_card_says_every_area_where_the_plan_names_none(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MoneyPlanManage, PermissionKey::AccessAreaView);
        $this->api->answer('GET', '/api/v1/plans/'.self::PLAN, 200, self::plan(self::PLAN));

        $page = $this->get('/admin/plans/'.self::PLAN)->assertOk();

        $this->assertStringContainsString('data-testid="everyArea">Every area</p>', InPlace::part((string) $page->getContent(), 'planAreas'));
        $page->assertSee('href="http://localhost/admin/plans/'.self::PLAN.'/areas/edit" data-mh-modal data-mh-target="'.ShowPlan::AREAS.'" data-testid="editPlanAreas">Edit areas</a>', false);
        $page->assertSeeInOrder(['Edit the plan', 'Areas', 'Hours', 'Every hour']);
    }

    public function test_the_areas_card_names_each_area_with_a_link_to_its_page(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MoneyPlanManage, PermissionKey::AccessAreaView);
        $this->api->answer('GET', '/api/v1/plans/'.self::PLAN, 200, self::plan(self::PLAN, ['areas' => [self::summary('laser', 'Glass shop'), self::summary('wood', 'Wood shop')]]));

        $card = InPlace::part((string) $this->get('/admin/plans/'.self::PLAN)->assertOk()->getContent(), 'planAreas');

        $this->assertMatchesRegularExpression('#<a href="http://localhost/admin/areas/'.self::id('laser').'">Glass shop</a>.*<a href="http://localhost/admin/areas/'.self::id('wood').'">Wood shop</a>#s', $card);
        $this->assertStringNotContainsString('Every area', $card);
    }

    public function test_edit_areas_offers_the_tree_with_a_retired_area_the_plan_grants_ticked_and_marked_and_no_other_retired_one(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MoneyPlanManage, PermissionKey::AccessAreaView);
        $this->api->answer('GET', '/api/v1/plans/'.self::PLAN, 200, self::plan(self::PLAN, ['areas' => [self::summary('old', 'Old shop'), self::summary('wood', 'Wood shop')]]));
        $this->api->answer('GET', '/api/v1/areas', 200, self::page([
            PlaceScreensTest::area('building', 'Building'),
            PlaceScreensTest::area('wood', 'Wood shop', 'building'),
            PlaceScreensTest::area('laser', 'Glass shop', 'building'),
            ['retiredAt' => PlaceScreensTest::moment()] + PlaceScreensTest::area('old', 'Old shop'),
            ['retiredAt' => PlaceScreensTest::moment()] + PlaceScreensTest::area('gone', 'Gone shop'),
        ]));

        $form = $this->get('/admin/plans/'.self::PLAN.'/areas/edit')->assertOk();

        $form->assertSeeInOrder(['Areas of Sample plan', 'An area includes everything inside it. Leave every box empty to grant every area.', 'A retired area that is unticked and saved can\'t be granted again.', 'Building', 'Glass shop', 'Wood shop', 'Old shop (retired)', 'Save'], false);
        $html = (string) $form->getContent();
        $this->assertMatchesRegularExpression('#<label class="form-check mh-inside-1">\s*<input class="form-check-input" type="checkbox" name="areaIds\[\]" value="'.self::id('wood').'" checked#', $html, 'An area is stepped in under the area it is inside, ticked where the plan grants it.');
        $this->assertMatchesRegularExpression('#value="'.self::id('old').'" checked#', $html, 'A retired area the plan grants is ticked, so a save keeps it.');
        $this->assertMatchesRegularExpression('#value="'.self::id('laser').'"\s+data-testid#', $html, 'An area the plan does not grant is not ticked.');
        $this->assertStringNotContainsString('Gone shop', $html, 'A retired area the plan does not grant is not offered.');
        $form->assertSee('<input type="hidden" name="etag" value="'.e(self::PLAN_TAG).'">', false)->assertSee('name="_method" value="PUT"', false);
    }

    public function test_a_save_of_the_areas_sends_the_ids_ticked_with_the_plans_tag_and_redraws_the_card_and_the_plans_form_in_place(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MoneyPlanManage, PermissionKey::AccessAreaView);
        $page = 'http://localhost/admin/plans/'.self::PLAN;
        $after = self::plan(self::PLAN, ['etag' => self::NEWER, 'areas' => [self::summary('old', 'Old shop'), self::summary('wood', 'Wood shop')]]);
        $this->api->answer('PUT', '/api/v1/plans/'.self::PLAN.'/areas', 200, $after);
        $this->api->answer('GET', '/api/v1/plans/'.self::PLAN, 200, $after);

        $this->call('PUT', '/admin/plans/'.self::PLAN.'/areas', ['areaIds' => [self::id('wood'), self::id('old')], 'etag' => self::PLAN_TAG], [], [], InPlace::fromModal($page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);

        $calls = $this->api->callsTo('PUT', '/api/v1/plans/'.self::PLAN.'/areas');
        $this->assertSame(['areaIds' => [self::id('wood'), self::id('old')]], $calls[0]['body']);
        $this->assertSame(self::PLAN_TAG, $calls[0]['headers']['If-Match'] ?? null);
        $redrawn = (string) $this->get($page, InPlace::read(ShowPlan::AREAS))->assertOk()->getContent();
        $parts = InPlace::parts($redrawn, ShowPlan::AREAS);
        $this->assertStringContainsString('Old shop', $parts['planAreas']);
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::NEWER).'">', $parts['planEdit'], 'The plan\'s form carries the tag the save moved it to.');
        $this->assertStringContainsString('data-mh-notice data-testid="done">Areas saved.</div>', $redrawn);
    }

    public function test_no_area_ticked_sends_an_empty_list(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MoneyPlanManage, PermissionKey::AccessAreaView);
        $this->api->answer('PUT', '/api/v1/plans/'.self::PLAN.'/areas', 200, self::plan(self::PLAN));

        $this->put('/admin/plans/'.self::PLAN.'/areas', ['etag' => self::PLAN_TAG])->assertRedirect('/admin/plans/'.self::PLAN);

        $this->assertSame(['areaIds' => []], $this->api->callsTo('PUT', '/api/v1/plans/'.self::PLAN.'/areas')[0]['body']);
    }

    public function test_a_refused_area_is_drawn_beside_its_tick_with_what_was_ticked_kept(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MoneyPlanManage, PermissionKey::AccessAreaView);
        $this->api->answer('PUT', '/api/v1/plans/'.self::PLAN.'/areas', 422, self::refusal('unknownReference', 'One of the areas is not one you can choose.', ['areaIds.1' => 'This area is not one you can choose.']));
        $this->api->answer('GET', '/api/v1/plans/'.self::PLAN, 200, self::plan(self::PLAN));
        $this->api->answer('GET', '/api/v1/areas', 200, self::page([PlaceScreensTest::area('laser', 'Glass shop'), PlaceScreensTest::area('wood', 'Wood shop')]));

        $this->put('/admin/plans/'.self::PLAN.'/areas', ['areaIds' => [self::id('laser'), self::id('wood')], 'etag' => self::PLAN_TAG])->assertRedirect('/admin/plans/'.self::PLAN.'/areas/edit');

        $form = (string) $this->get('/admin/plans/'.self::PLAN.'/areas/edit')->assertOk()->assertSeeInOrder(['data-testid="refusal"', 'One of the areas is not one you can choose.'], false)->getContent();
        $this->assertMatchesRegularExpression('#value="'.self::id('laser').'" checked#', $form, 'What was ticked is kept.');
        $this->assertMatchesRegularExpression('#value="'.self::id('wood').'" checked data-testid="planArea">\s*<span class="form-check-label">Wood shop</span>\s*</label>\s*<div class="invalid-feedback d-block" data-testid="planAreaFault">This area is not one you can choose.</div>#', $form, 'It is drawn beside the tick it names.');
        $this->assertSame(1, substr_count($form, 'data-testid="planAreaFault"'));
    }

    public function test_the_hours_card_draws_one_row_for_each_period_midnight_among_them(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MoneyPlanManage);
        $this->api->answer('GET', '/api/v1/plans/'.self::PLAN, 200, self::plan(self::PLAN, ['hours' => [self::period('monday', '09:00', '17:00'), self::period('friday', '18:00', '24:00')]]));

        $page = $this->get('/admin/plans/'.self::PLAN)->assertOk();
        $card = InPlace::part((string) $page->getContent(), 'planHours');

        $this->assertMatchesRegularExpression('#<li data-testid="hoursPeriod">Monday 9:00 am – 5:00 pm</li>\s*<li data-testid="hoursPeriod">Friday 6:00 pm – midnight</li>#', $card);
        $this->assertStringNotContainsString('Every hour', $card);
        $this->assertStringContainsString('href="http://localhost/admin/plans/'.self::PLAN.'/hours/edit" data-mh-modal data-mh-target="'.ShowPlan::HOURS.'" data-testid="editPlanHours">Edit hours</a>', (string) $page->getContent());
    }

    public function test_edit_hours_draws_a_row_for_each_period_and_add_under_them(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MoneyPlanManage);
        $this->api->answer('GET', '/api/v1/plans/'.self::PLAN, 200, self::plan(self::PLAN, ['hours' => [self::period('monday', '09:00', '17:00'), self::period('tuesday', '09:00', '17:00')]]));

        $form = $this->get('/admin/plans/'.self::PLAN.'/hours/edit')->assertOk();

        $form->assertSeeInOrder(['Hours of Sample plan', 'Use 24-hour time, such as 09:00 and 17:30, in the organization&#039;s time zone. Use 24:00 for midnight. With no hours, every hour is allowed.', 'Day', 'Opens', 'Closes', 'Remove', '+ Add hours', 'Save'], false);
        $html = (string) preg_replace('#<template data-mh-repeater-template>.*?</template>#s', '', (string) $form->getContent());
        $this->assertSame(2, substr_count($html, 'data-testid="hoursRow"'), 'A row for each period, and no empty one.');
        $this->assertMatchesRegularExpression('#name="hours\[1\]\[dayOfWeek\]">.*?<option value="tuesday" selected>Tuesday</option>#s', $html);
        $this->assertStringContainsString('name="hours[1][opens]" value="09:00"', $html);
        $this->assertStringNotContainsString('name="hours[2]', $html);
        $this->assertSame(2, substr_count($html, 'data-mh-repeater-remove>Remove</button>'), 'Each row has Remove.');
        $this->assertStringContainsString('value="add hours" formnovalidate data-mh-repeater-add>+ Add hours</button>', $html);
        $form->assertSee('<input type="hidden" name="etag" value="'.e(self::PLAN_TAG).'">', false);
    }

    public function test_a_save_of_the_hours_sends_the_rows_left_with_one_added_and_one_removed_and_redraws_the_card_in_place(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MoneyPlanManage);
        $page = 'http://localhost/admin/plans/'.self::PLAN;
        $after = self::plan(self::PLAN, ['etag' => self::NEWER, 'hours' => [self::period('monday', '09:00', '17:00'), self::period('saturday', '10:00', '24:00')]]);
        $this->api->answer('PUT', '/api/v1/plans/'.self::PLAN.'/hours', 200, $after);
        $this->api->answer('GET', '/api/v1/plans/'.self::PLAN, 200, $after);
        $rows = ['hours' => [
            0 => ['dayOfWeek' => 'monday', 'opens' => '09:00', 'closes' => '17:00'],
            2 => ['dayOfWeek' => 'saturday', 'opens' => ' 10:00', 'closes' => '24:00'],
        ], 'etag' => self::PLAN_TAG];

        $this->call('PUT', '/admin/plans/'.self::PLAN.'/hours', $rows, [], [], InPlace::fromModal($page))->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);

        $calls = $this->api->callsTo('PUT', '/api/v1/plans/'.self::PLAN.'/hours');
        $this->assertSame(['hours' => [['dayOfWeek' => 'monday', 'opens' => '09:00', 'closes' => '17:00'], ['dayOfWeek' => 'saturday', 'opens' => '10:00', 'closes' => '24:00']]], $calls[0]['body']);
        $this->assertSame(self::PLAN_TAG, $calls[0]['headers']['If-Match'] ?? null);
        $redrawn = (string) $this->get($page, InPlace::read(ShowPlan::HOURS))->assertOk()->getContent();
        $parts = InPlace::parts($redrawn, ShowPlan::HOURS);
        $this->assertStringContainsString('Saturday 10:00 am – midnight', $parts['planHours']);
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::NEWER).'">', $parts['planEdit']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">Hours saved.</div>', $redrawn);
    }

    public function test_a_refused_period_is_drawn_beside_its_row_with_what_was_typed_kept(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MoneyPlanManage);
        $this->api->answer('PUT', '/api/v1/plans/'.self::PLAN.'/hours', 400, self::refusal('malformed', 'A period has to close after it opens.', ['hours.1.closes' => 'Give a time after it opens.']));
        $this->api->answer('GET', '/api/v1/plans/'.self::PLAN, 200, self::plan(self::PLAN));
        $rows = ['hours' => [
            0 => ['dayOfWeek' => 'monday', 'opens' => '', 'closes' => ''],
            1 => ['dayOfWeek' => 'monday', 'opens' => '09:00', 'closes' => '17:00'],
            2 => ['dayOfWeek' => 'friday', 'opens' => '18:00', 'closes' => '07:00'],
            3 => ['dayOfWeek' => 'monday', 'opens' => '', 'closes' => ''],
        ], 'etag' => self::PLAN_TAG];

        $this->put('/admin/plans/'.self::PLAN.'/hours', $rows)->assertRedirect('/admin/plans/'.self::PLAN.'/hours/edit');

        $form = (string) $this->get('/admin/plans/'.self::PLAN.'/hours/edit')->assertOk()->assertSeeInOrder(['data-testid="refusal"', 'A period has to close after it opens.', 'Day'], false)->getContent();
        $this->assertStringContainsString('name="hours[2][closes]" value="07:00"', $form, 'What was typed is kept.');
        $this->assertMatchesRegularExpression('#name="hours\[2\]\[closes\]" value="07:00".*?data-testid="hoursRowFault">Give a time after it opens.</div>\s*</div>\s*</div>\s*</div>\s*<button[^>]*value="remove hours 2"#s', $form, 'It is drawn beside the row it came from, the third on the form.');
        $this->assertSame(1, substr_count($form, 'data-testid="hoursRowFault"'));
    }

    public function test_a_save_over_another_change_is_drawn_again_in_place_with_the_current_hours_and_the_tag_it_was_sent_with(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MoneyPlanManage);
        $this->api->answer('PUT', '/api/v1/plans/'.self::PLAN.'/hours', 412, self::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->answer('GET', '/api/v1/plans/'.self::PLAN, 200, self::plan(self::PLAN, ['etag' => self::NEWER, 'hours' => [self::period('sunday', '12:00', '18:00')]]));

        $this->put('/admin/plans/'.self::PLAN.'/hours', ['hours' => [0 => ['dayOfWeek' => 'monday', 'opens' => '08:00', 'closes' => '12:00']], 'etag' => self::PLAN_TAG])
            ->assertRedirect('/admin/plans/'.self::PLAN.'/hours/edit');

        $form = $this->get('/admin/plans/'.self::PLAN.'/hours/edit')->assertOk();
        $form->assertSeeInOrder(['Someone changed this since you opened it. Open it again and make your change there.', 'Current hours: Sunday 12:00 pm – 6:00 pm.', 'Day'], false);
        $form->assertSee('name="hours[0][opens]" value="08:00"', false)->assertSee('<input type="hidden" name="etag" value="'.e(self::PLAN_TAG).'">', false);
    }

    public function test_edit_areas_and_edit_hours_are_drawn_disabled_for_who_may_not_manage_plans(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::AccessAreaView);
        $this->api->answer('GET', '/api/v1/plans/'.self::PLAN, 200, self::plan(self::PLAN));

        $page = $this->get('/admin/plans/'.self::PLAN)->assertOk();

        self::assertControlDisabled($page, 'editPlanAreas');
        self::assertControlDisabled($page, 'editPlanHours');
        $page->assertSee('Every area')->assertSee('Every hour');
    }

    public function test_edit_areas_is_drawn_disabled_for_who_may_not_see_areas_and_the_names_carry_no_link(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MoneyPlanManage);
        $this->api->answer('GET', '/api/v1/plans/'.self::PLAN, 200, self::plan(self::PLAN, ['areas' => [self::summary('wood', 'Wood shop')]]));

        $page = $this->get('/admin/plans/'.self::PLAN)->assertOk();

        self::assertControlDisabled($page, 'editPlanAreas');
        $page->assertSee('data-testid="editPlanHours">Edit hours</a>', false)->assertSee('Wood shop')->assertDontSee('/admin/areas/'.self::id('wood'), false);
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
     * A period as the API answers it.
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
