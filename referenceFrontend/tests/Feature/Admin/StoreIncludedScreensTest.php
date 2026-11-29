<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Support\Admin\MembershipWords;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\ItemAnswers as S;

/**
 * The admin's Store where units of an item are included with a plan, a role or a certification
 * (docs/design.md SVC-11), with the client faked: the item form's fieldset of what includes its units, with
 * its rows sent whole, each in its own type's field, a type the person may not list drawn disabled with its
 * rows kept, and a plan the list lacks kept, hidden for an item with no numbered units; the
 * item's page that says what includes its units; a recurring item, on its page and on a person's, that
 * says what it is included with or that it is no longer; and the rows' refusals in the server's words.
 */
final class StoreIncludedScreensTest extends AdminScreenTestCase
{
    /**
     * The tote, whose units the Supporting plan, a plan the list no longer gives and a role include.
     *
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function tote(array $fields = []): array
    {
        return S::item('tote', 'Storage bin', ['includedUnits' => [
            ['id' => A::id('rowOne'), 'etag' => '"r561b6a52c9da82f672577fe8e1f95539"', 'type' => 'plan', 'units' => 2, 'plan' => ['id' => A::id('supporting'), 'etag' => '"r4cc2fcf8fe4da4870ae42cb774fc79f8"', 'name' => 'Supporting']],
            ['id' => A::id('rowTwo'), 'etag' => '"r81df253ec811eefd968425f1192897fc"', 'type' => 'plan', 'units' => 1, 'plan' => ['id' => A::id('founding'), 'etag' => '"rab593d91a5c7fe05d5c7aefd7bdc79ee"', 'name' => 'Founding']],
            ['id' => A::id('rowThree'), 'etag' => '"rd35cfa7d39818b6ef4f1561f195a92c9"', 'type' => 'role', 'units' => 3, 'role' => ['id' => A::id('steward'), 'etag' => '"r024d3edbb66e0250e4c47d053ba9bd75"', 'name' => 'Shop steward']],
        ], ...$fields]);
    }

    /**
     * The form's fields for the tote as it stands, with these rows of included units.
     *
     * @param  list<array<string, string>>  $rows  The rows.
     * @return array<string, mixed>
     */
    private static function toteForm(array $rows): array
    {
        return ['name' => 'Storage bin', 'takenBy' => 'membersInGoodStanding', 'prices' => [['term' => 'monthly', 'amount' => '5']], 'gracePeriodDays' => '14',
            'includedUnitsDrawn' => '1', 'includedUnits' => $rows, 'etag' => '"r5d0e9f1a2b3c4d5e6f708192a3b4c5d6"'];
    }

    /**
     * A page's markup without the templates of empty rows (<x-repeater>), which no browser draws.
     *
     * @param  string  $content  The page's markup.
     */
    private static function withoutTemplates(string $content): string
    {
        return (string) preg_replace('#<template data-mh-repeater-template>.*?</template>#s', '', $content);
    }

    public function test_the_form_of_an_item_with_numbered_units_draws_its_rows_and_sends_them_whole(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit']);
        $toteId = A::id('tote');
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, self::tote());
        $this->api->answer('GET', '/api/v1/plans', 200, A::list([S::plan('supporting', 'Supporting'), S::plan('family', 'Family')]));

        $form = $this->get('/admin/store/'.$toteId);

        $form->assertSeeInOrder(['Grace period', 'Prices', 'Included with<', 'value="'.A::id('supporting').'" selected>Supporting', 'value="2"', 'value="remove includedUnits 0"',
            'value="'.A::id('founding').'" selected>Founding', 'value="1"', 'Shop steward (role), 3 units', 'data-mh-repeater-template', 'Choose a plan', 'value="add includedUnits" formnovalidate data-mh-repeater-add>+ Add plan, role or certification</button>'], false);
        $this->assertSame(3, substr_count(self::withoutTemplates((string) $form->getContent()), 'data-testid="includedRow"'), 'A row for each row the item has, and no empty one.');
        $form->assertDontSee('[delete]', false);
        $this->assertSame(['limit' => '200'], $this->api->callsTo('GET', '/api/v1/plans')[0]['query']);
        $this->api->answer('PATCH', '/api/v1/items/'.$toteId, 200, self::tote());

        $this->patch('/admin/store/'.$toteId, self::toteForm([
            ['type' => 'plan', 'planId' => A::id('supporting'), 'units' => '4'],
            ['type' => 'role', 'roleId' => A::id('steward'), 'units' => '3'],
            ['type' => 'plan', 'planId' => A::id('family'), 'units' => '1'],
        ]))->assertRedirect('/admin/store/'.$toteId);

        $this->assertSame([['type' => 'plan', 'units' => 4, 'planId' => A::id('supporting')], ['type' => 'role', 'units' => 3, 'roleId' => A::id('steward')],
            ['type' => 'plan', 'units' => 1, 'planId' => A::id('family')]], $this->api->callsTo('PATCH', '/api/v1/items/'.$toteId)[0]['body']['includedUnits'] ?? null);
    }

    public function test_the_form_offers_plans_roles_and_certifications_and_sends_each_row_in_its_own_types_field(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit', 'system.role.view', 'certifications.certification.view']);
        $toteId = A::id('tote');
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, self::tote());
        $this->api->answer('GET', '/api/v1/plans', 200, A::list([S::plan('supporting', 'Supporting')]));
        $this->api->answer('GET', '/api/v1/roles', 200, A::list([A::role('steward', 'Shop steward'), A::role('host', 'Host')]));
        $this->api->answer('GET', '/api/v1/certifications', 200, A::list([S::certification('laser', 'Laser cutter'), S::certification('old', 'Old lathe', A::MOMENT)]));

        $form = (string) $this->get('/admin/store/'.$toteId)->assertOk()->getContent();

        $this->assertStringContainsString('value="'.A::id('steward').'" selected>Shop steward', $form);
        $this->assertStringContainsString('>Choose a certification<', $form);
        $this->assertStringContainsString('>Laser cutter<', $form);
        $this->assertStringNotContainsString('Old lathe', $form, 'A retired certification is not offered.');
        $this->assertStringNotContainsString('-type-hint"', $form);
        $this->assertSame(['limit' => '200'], $this->api->callsTo('GET', '/api/v1/roles')[0]['query']);
        $this->api->answer('PATCH', '/api/v1/items/'.$toteId, 200, self::tote());

        $this->patch('/admin/store/'.$toteId, self::toteForm([
            ['type' => 'plan', 'planId' => A::id('supporting'), 'roleId' => '', 'certificationId' => '', 'units' => '2'],
            ['type' => 'role', 'planId' => '', 'roleId' => A::id('host'), 'certificationId' => '', 'units' => '1'],
            ['type' => 'certification', 'planId' => '', 'roleId' => '', 'certificationId' => A::id('laser'), 'units' => '3'],
        ]))->assertRedirect('/admin/store/'.$toteId);

        $this->assertSame([['type' => 'plan', 'units' => 2, 'planId' => A::id('supporting')], ['type' => 'role', 'units' => 1, 'roleId' => A::id('host')],
            ['type' => 'certification', 'units' => 3, 'certificationId' => A::id('laser')]], $this->api->callsTo('PATCH', '/api/v1/items/'.$toteId)[0]['body']['includedUnits'] ?? null);
    }

    public function test_a_type_the_person_may_not_list_is_drawn_disabled_and_its_row_is_kept(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit', 'certifications.certification.view']);
        $toteId = A::id('tote');
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, self::tote());
        $this->api->answer('GET', '/api/v1/plans', 200, A::list([S::plan('supporting', 'Supporting')]));
        $this->api->answer('GET', '/api/v1/certifications', 200, A::list([S::certification('laser', 'Laser cutter')]));

        $form = (string) $this->get('/admin/store/'.$toteId)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/value="role"\s+disabled>Role</', $form);
        $this->assertMatchesRegularExpression('/value="certification"\s*>Certification</', $form);
        $this->assertStringContainsString('-type-hint">You can&#039;t see the roles.<', $form);
        $this->assertStringContainsString('data-testid="includedKept">Shop steward (role), 3 units', $form);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/roles'), 'A list the person may not read is not asked for.');
    }

    public function test_every_row_removed_sends_an_empty_list_and_a_new_item_sends_its_rows_while_it_has_numbered_units(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit']);
        $toteId = A::id('tote');
        $this->api->answer('PATCH', '/api/v1/items/'.$toteId, 200, self::tote());
        $this->patch('/admin/store/'.$toteId, self::toteForm([['type' => 'plan', 'planId' => '', 'units' => '']]));
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/items/'.$toteId)[0]['body']['includedUnits'] ?? null);

        $this->api->answer('GET', '/api/v1/plans', 200, A::list([S::plan('supporting', 'Supporting')]));
        $this->assertMatchesRegularExpression('#data-testid="includedField"\s+data-mh-enabled-when="numbered:1"\s*>\s*<legend class="form-label">Included with</legend>\s*'
            .'<div class="form-hint mb-2" data-mh-disabled-words hidden data-testid="includedNumberedOnly">Only for an item with numbered units\.</div>#', (string) $this->get('/admin/store/new')->getContent(),
            'On a new item the rows are disabled, with the words that say why, while it has no numbered units.');
        $this->api->answer('POST', '/api/v1/items', 201, S::item('tote', 'Storage bin'));
        $new = ['name' => 'Storage bin', 'donation' => '0', 'takenBy' => 'membersInGoodStanding', 'prices' => [['term' => 'monthly', 'amount' => '5']], 'gracePeriodDays' => '0',
            'includedUnitsDrawn' => '1', 'includedUnits' => [['type' => 'plan', 'planId' => A::id('supporting'), 'units' => '2']]];
        $this->post('/admin/store', ['numbered' => '1'] + $new);
        $this->post('/admin/store', ['numbered' => '0'] + $new);

        $sent = $this->api->callsTo('POST', '/api/v1/items');
        $this->assertSame([['type' => 'plan', 'units' => 2, 'planId' => A::id('supporting')]], $sent[0]['body']['includedUnits'] ?? null);
        $this->assertIsArray($sent[1]['body']);
        $this->assertArrayNotHasKey('includedUnits', $sent[1]['body'], 'An item with no numbered units sends no rows.');
    }

    public function test_where_no_type_can_be_listed_add_is_drawn_disabled_with_the_reason_and_a_row_kept_is_sent_as_it_is(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit']);
        $toteId = A::id('tote');
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, self::tote());
        $this->api->answer('GET', '/api/v1/plans', 503, A::refusal('unavailable', 'Not now.'));

        $form = self::withoutTemplates((string) $this->get('/admin/store/'.$toteId)->assertOk()->getContent());

        $this->assertMatchesRegularExpression('/data-testid="includedDenied">You can&#039;t see the roles\. You can&#039;t see the certifications\.<\/div>/', $form);
        $this->assertStringContainsString('value="add includedUnits" formnovalidate data-mh-repeater-add disabled aria-describedby="item-includedDenied">+ Add plan, role or certification</button>', $form);
        $this->assertSame(3, substr_count($form, 'data-testid="includedKept"'), 'Each row the item has is kept as it is.');
    }

    public function test_with_script_off_add_and_remove_send_the_form_back_with_the_rows_as_typed_and_save_nothing(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit']);
        $toteId = A::id('tote');
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, self::tote());
        $this->api->answer('GET', '/api/v1/plans', 200, A::list([S::plan('supporting', 'Supporting'), S::plan('family', 'Family')]));

        $this->patch('/admin/store/'.$toteId, self::toteForm([['type' => 'plan', 'planId' => A::id('family'), 'units' => '4']]) + ['mhRepeater' => 'add includedUnits'])
            ->assertRedirect('/admin/store/'.$toteId);

        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/items/'.$toteId), 'Add saves nothing.');
        $form = self::withoutTemplates((string) $this->get('/admin/store/'.$toteId)->assertOk()->getContent());
        $this->assertSame(2, substr_count($form, 'data-testid="includedRow"'), 'The row typed, and one more.');
        $this->assertStringContainsString('value="'.A::id('family').'" selected>Family', $form);
        $this->assertStringContainsString('name="includedUnits[1][units]" value=""', $form);
    }

    public function test_the_form_of_an_item_with_no_numbered_units_draws_included_with_disabled_with_no_rows_and_reads_no_plans(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit']);
        $kitId = A::id('kit');
        $this->api->answer('GET', '/api/v1/items/'.$kitId, 200, S::item('kit', 'Starter kit', ['numbered' => false, 'units' => null, 'freeUnits' => null, 'includedUnits' => []]));

        $form = (string) $this->get('/admin/store/'.$kitId)->assertOk()->assertDontSee('includedUnitsDrawn')->getContent();

        $this->assertMatchesRegularExpression('#<fieldset class="mb-3" data-testid="includedField" disabled aria-describedby="item-includedNumbered">\s*<legend class="form-label">Included with</legend>\s*'
            .'<div class="form-hint" id="item-includedNumbered" data-testid="includedNumberedOnly">Only for an item with numbered units\.</div>\s*</fieldset>#', $form);

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/plans'));
    }

    public function test_the_rows_refusals_are_drawn_in_the_fieldset_in_the_servers_words_and_the_forms_own(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit']);
        $toteId = A::id('tote');
        $this->api->answer('PATCH', '/api/v1/items/'.$toteId, 422, A::refusal('unknownReference', 'There is no such plan.', ['includedUnits.0.planId' => 'There is no such plan.']));

        $this->from('/admin/store/'.$toteId)->patch('/admin/store/'.$toteId, self::toteForm([['type' => 'plan', 'planId' => A::id('gone'), 'units' => '2']]))
            ->assertRedirect('/admin/store/'.$toteId);
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, self::tote());
        $this->api->answer('GET', '/api/v1/plans', 200, A::list([S::plan('supporting', 'Supporting')]));
        $form = $this->get('/admin/store/'.$toteId);

        $form->assertSeeInOrder(['Included with<', 'data-testid="includedFault">There is no such plan.', 'data-testid="includedRow"', '+ Add plan, role or certification'], false);
        $this->assertSame(1, substr_count(self::withoutTemplates((string) $form->getContent()), 'data-testid="includedRow"'), 'The rows as they were typed.');

        $this->patch('/admin/store/'.$toteId, self::toteForm([['type' => 'plan', 'planId' => A::id('supporting'), 'units' => '0']]))->assertRedirect();
        $this->assertCount(1, $this->api->callsTo('PATCH', '/api/v1/items/'.$toteId), 'A row that cannot be sent sends nothing.');
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, self::tote());
        $this->get('/admin/store/'.$toteId)->assertSee('data-testid="includedFault">Enter a whole number of units, 1 or more.', false);
    }

    public function test_the_items_page_says_under_the_rows_what_includes_its_units_or_that_no_plan_does(): void
    {
        $this->signInHolding(['members.item.create', 'members.item.edit']);
        $toteId = A::id('tote');
        $certificationRow = ['id' => A::id('rowFour'), 'etag' => '"r4059eec918a338a9c6eb75e0d33b051f"', 'type' => 'certification', 'units' => 1, 'certification' => ['id' => A::id('laser'), 'etag' => '"rc31f6d7a5417ec8a4e7008ed3e507227"', 'name' => 'Laser cutter']];
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, self::tote(['includedUnits' => [...self::tote()['includedUnits'], $certificationRow]]));
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, self::tote(['includedUnits' => []]));

        $this->api->fallback('GET', '/api/v1/plans', 200, A::list([S::plan('supporting', 'Supporting')]));

        $html = (string) $this->get('/admin/store/'.$toteId)->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#data-testid="includedField".*data-testid="itemIncluded">Included with: Supporting, 2 units; Founding, 1 unit; Shop steward \(role\), 3 units; Laser cutter \(certification\), 1 unit\.<#s',
            InPlace::part($html, 'itemBody'), 'The line stands under the rows, in the Prices section of the form.');

        $this->assertStringContainsString('data-testid="itemIncluded">Included with no plan.<', InPlace::part((string) $this->get('/admin/store/'.$toteId)->getContent(), 'itemBody'));
    }

    public function test_a_recurring_item_says_what_it_is_included_with_and_once_in_grace_until_when_it_is_kept(): void
    {
        $this->signInHolding(['members.recurringItem.view']);
        $id = A::id('holding');
        $included = ['includedWith' => S::includedWithPlan('supporting', 'Supporting'), 'yours' => ['mayEnd' => true, 'renewal' => null]];
        $this->api->answer('GET', '/api/v1/recurringItems/'.$id, 200, S::holding('holding', 'member', 'Sample Member', $included));
        $this->api->answer('GET', '/api/v1/recurringItems/'.$id, 200, S::holding('holding', 'member', 'Sample Member', ['state' => 'grace', 'graceEndsOn' => S::day('+9 days')] + $included));

        $this->get('/admin/store/recurring/'.$id)->assertSeeInOrder(['Amount', 'data-testid="recurringAmount">Included<', 'data-testid="recurringIncluded">Included with Supporting<'], false);

        $this->get('/admin/store/recurring/'.$id)->assertSeeInOrder(['data-testid="recurringAmount">$5.00<', 'No longer included. Kept until '.MembershipWords::day(S::day('+9 days')).'.'], false);
    }

    public function test_a_recurring_item_included_with_a_role_or_a_certification_says_which(): void
    {
        $this->signInHolding(['members.recurringItem.view', 'members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view']);
        $id = A::id('holding');
        $this->api->answer('GET', '/api/v1/recurringItems/'.$id, 200, S::holding('holding', 'member', 'Sample Member',
            ['includedWith' => S::includedWith('role', 'steward', 'Shop steward'), 'yours' => ['mayEnd' => true, 'renewal' => null]]));

        $this->get('/admin/store/recurring/'.$id)->assertSee('data-testid="recurringIncluded">Included with the role Shop steward<', false);

        $personId = A::id('member');
        $this->api->answer('GET', '/api/v1/people/'.$personId.'/privatePhoto', 404, A::refusal('notFound', 'There is no such photo.'));
        $this->api->answer('GET', '/api/v1/people/'.$personId, 200, A::person('member', 'Sample Member'));
        $this->api->answer('GET', '/api/v1/people/'.$personId.'/recurringItems', 200, A::list([
            S::holding('holding', 'member', 'Sample Member', ['includedWith' => S::includedWith('certification', 'laser', 'Laser cutter')]),
        ]));

        $card = InPlace::part((string) $this->get('/admin/people/'.$personId)->assertOk()->getContent(), 'personRecurring');
        $this->assertStringContainsString('Included with the certification Laser cutter', $card);
    }

    public function test_a_persons_card_says_under_each_item_what_it_is_included_with(): void
    {
        $this->signInHolding(['members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view', 'members.recurringItem.view']);
        $personId = A::id('member');
        $noPhoto = A::refusal('notFound', 'There is no such photo.');
        $this->api->answer('GET', '/api/v1/people/'.$personId.'/privatePhoto', 404, $noPhoto);
        $this->api->answer('GET', '/api/v1/people/'.$personId, 200, A::person('member', 'Sample Member'));
        $this->api->answer('GET', '/api/v1/people/'.$personId.'/recurringItems', 200, A::list([
            S::holding('holding', 'member', 'Sample Member', ['includedWith' => S::includedWithPlan('supporting', 'Supporting')]),
            S::holding('other', 'member', 'Sample Member', ['state' => 'expired', 'includedWith' => S::includedWithPlan('supporting', 'Supporting'), 'graceEndsOn' => S::day('-1 days')]),
            S::holding('paid', 'member', 'Sample Member'),
        ]));

        $card = InPlace::part((string) $this->get('/admin/people/'.$personId)->assertOk()->getContent(), 'personRecurring');

        $this->assertStringContainsString('Included with Supporting', $card);
        $this->assertStringContainsString('No longer included. Expired after '.MembershipWords::day(S::day('-1 days')).'.', $card);
        $this->assertSame(2, substr_count($card, 'data-testid="holdingIncluded"'), 'A holding never included says nothing of it.');
    }
}
