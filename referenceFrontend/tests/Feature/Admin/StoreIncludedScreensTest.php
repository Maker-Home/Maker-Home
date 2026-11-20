<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Support\Admin\MembershipWords;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\ItemAnswers as S;

/**
 * The admin's Store where units of an item are included with a plan (docs/design.md SVC-11), with the
 * client faked: the item form's fieldset of the plans that include its units, with its rows sent whole and
 * a row of another type or of a plan the list lacks kept, hidden for an item with no numbered units; the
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
        return S::item('tote', 'Storage tote', ['includedUnits' => [
            ['id' => A::id('rowOne'), 'type' => 'plan', 'units' => 2, 'plan' => ['id' => A::id('supporting'), 'name' => 'Supporting']],
            ['id' => A::id('rowTwo'), 'type' => 'plan', 'units' => 1, 'plan' => ['id' => A::id('founding'), 'name' => 'Founding']],
            ['id' => A::id('rowThree'), 'type' => 'role', 'units' => 3, 'role' => ['id' => A::id('steward'), 'name' => 'Shop steward']],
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
        return ['name' => 'Storage tote', 'takenBy' => 'membersInGoodStanding', 'prices' => [['term' => 'monthly', 'amount' => '5']], 'gracePeriodDays' => '14',
            'includedUnitsDrawn' => '1', 'includedUnits' => $rows];
    }

    public function test_the_form_of_an_item_with_numbered_units_draws_its_rows_and_sends_them_whole(): void
    {
        $this->signInHolding(['money.item.manage']);
        $toteId = A::id('tote');
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, self::tote());
        $this->api->answer('GET', '/api/v1/plans', 200, A::list([S::plan('supporting', 'Supporting'), S::plan('family', 'Family')]));

        $form = $this->get('/admin/store/'.$toteId.'/edit');

        $form->assertSeeInOrder(['Prices', 'Included with plans', 'value="'.A::id('supporting').'" selected>Supporting', 'value="2"', 'Delete',
            'value="'.A::id('founding').'" selected>Founding', 'value="1"', 'Shop steward, 3 units', 'Add a plan', 'Choose a plan', 'Grace period'], false);
        $this->assertSame(4, substr_count((string) $form->getContent(), 'data-testid="includedRow"'), 'A row for each row the item has, and one to add.');
        $this->assertSame(['limit' => '200'], $this->api->callsTo('GET', '/api/v1/plans')[0]['query']);
        $this->api->answer('PATCH', '/api/v1/items/'.$toteId, 200, self::tote());

        $this->patch('/admin/store/'.$toteId, self::toteForm([
            ['type' => 'plan', 'planId' => A::id('supporting'), 'units' => '4'],
            ['type' => 'plan', 'planId' => A::id('founding'), 'units' => '1', 'delete' => '1'],
            ['type' => 'role', 'roleId' => A::id('steward'), 'units' => '3'],
            ['type' => 'plan', 'planId' => A::id('family'), 'units' => '1'],
        ]))->assertRedirect('/admin/store/'.$toteId);

        $this->assertSame([['type' => 'plan', 'units' => 4, 'planId' => A::id('supporting')], ['type' => 'role', 'units' => 3, 'roleId' => A::id('steward')],
            ['type' => 'plan', 'units' => 1, 'planId' => A::id('family')]], $this->api->callsTo('PATCH', '/api/v1/items/'.$toteId)[0]['body']['includedUnits'] ?? null);
    }

    public function test_every_row_deleted_sends_an_empty_list_and_a_new_item_sends_its_rows_while_it_has_numbered_units(): void
    {
        $this->signInHolding(['money.item.manage']);
        $toteId = A::id('tote');
        $this->api->answer('PATCH', '/api/v1/items/'.$toteId, 200, self::tote());
        $this->patch('/admin/store/'.$toteId, self::toteForm([['type' => 'plan', 'planId' => A::id('supporting'), 'units' => '2', 'delete' => '1'], ['type' => 'plan', 'planId' => '', 'units' => '']]));
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/items/'.$toteId)[0]['body']['includedUnits'] ?? null);

        $this->api->answer('GET', '/api/v1/plans', 200, A::list([S::plan('supporting', 'Supporting')]));
        $this->get('/admin/store/new')->assertSee('data-testid="includedField"  data-mh-shown-when="numbered:1"', false);
        $this->api->answer('POST', '/api/v1/items', 201, S::item('tote', 'Storage tote'));
        $new = ['name' => 'Storage tote', 'donation' => '0', 'takenBy' => 'membersInGoodStanding', 'prices' => [['term' => 'monthly', 'amount' => '5']], 'gracePeriodDays' => '0',
            'includedUnitsDrawn' => '1', 'includedUnits' => [['type' => 'plan', 'planId' => A::id('supporting'), 'units' => '2']]];
        $this->post('/admin/store', ['numbered' => '1'] + $new);
        $this->post('/admin/store', ['numbered' => '0'] + $new);

        $sent = $this->api->callsTo('POST', '/api/v1/items');
        $this->assertSame([['type' => 'plan', 'units' => 2, 'planId' => A::id('supporting')]], $sent[0]['body']['includedUnits'] ?? null);
        $this->assertIsArray($sent[1]['body']);
        $this->assertArrayNotHasKey('includedUnits', $sent[1]['body'], 'An item with no numbered units sends no rows.');
    }

    public function test_the_form_of_an_item_with_no_numbered_units_has_no_rows_and_reads_no_plans(): void
    {
        $this->signInHolding(['money.item.manage']);
        $kitId = A::id('kit');
        $this->api->answer('GET', '/api/v1/items/'.$kitId, 200, S::item('kit', 'Starter kit', ['numbered' => false, 'units' => null, 'freeUnits' => null, 'includedUnits' => []]));

        $this->get('/admin/store/'.$kitId.'/edit')->assertOk()->assertDontSee('Included with plans')->assertDontSee('includedUnitsDrawn');

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/plans'));
    }

    public function test_the_rows_refusals_are_drawn_in_the_fieldset_in_the_servers_words_and_the_forms_own(): void
    {
        $this->signInHolding(['money.item.manage']);
        $toteId = A::id('tote');
        $this->api->answer('PATCH', '/api/v1/items/'.$toteId, 422, A::refusal('unknownReference', 'There is no such plan.', ['includedUnits.0.planId' => 'There is no such plan.']));

        $this->from('/admin/store/'.$toteId.'/edit')->patch('/admin/store/'.$toteId, self::toteForm([['type' => 'plan', 'planId' => A::id('gone'), 'units' => '2']]))
            ->assertRedirect('/admin/store/'.$toteId.'/edit');
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, self::tote());
        $this->api->answer('GET', '/api/v1/plans', 200, A::list([S::plan('supporting', 'Supporting')]));
        $form = $this->get('/admin/store/'.$toteId.'/edit');

        $form->assertSeeInOrder(['Included with plans', 'data-testid="includedFault">There is no such plan.', 'data-testid="includedRow"', 'Add a plan'], false);
        $this->assertSame(2, substr_count((string) $form->getContent(), 'data-testid="includedRow"'), 'The rows as they were typed, and one to add.');

        $this->patch('/admin/store/'.$toteId, self::toteForm([['type' => 'plan', 'planId' => A::id('supporting'), 'units' => '0']]))->assertRedirect();
        $this->assertCount(1, $this->api->callsTo('PATCH', '/api/v1/items/'.$toteId), 'A row that cannot be sent sends nothing.');
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, self::tote());
        $this->get('/admin/store/'.$toteId.'/edit')->assertSee('data-testid="includedFault">Enter a whole number of units, 1 or more.', false);
    }

    public function test_the_items_page_says_what_includes_its_units_or_that_no_plan_does_and_edit_redraws_it(): void
    {
        $this->signInHolding(['money.item.manage']);
        $toteId = A::id('tote');
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, self::tote());
        $this->api->answer('GET', '/api/v1/items/'.$toteId, 200, self::tote(['includedUnits' => []]));

        $html = (string) $this->get('/admin/store/'.$toteId)->assertOk()->getContent();
        $this->assertStringContainsString('Included with: Supporting, 2 units; Founding, 1 unit; Shop steward, 3 units.', InPlace::part($html, 'itemIncluded'));
        $this->assertStringContainsString('data-mh-target="itemHead itemIncluded" data-testid="editItem"', $html);

        $this->assertStringContainsString('Included with no plan.', InPlace::part((string) $this->get('/admin/store/'.$toteId)->getContent(), 'itemIncluded'));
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

    public function test_a_persons_card_says_under_each_item_what_it_is_included_with(): void
    {
        $this->signInHolding(['members.person.view', 'members.recurringItem.view']);
        $personId = A::id('member');
        $noPhoto = A::refusal('notFound', 'There is no such photo.');
        $this->api->answer('GET', '/api/v1/people/'.$personId.'/orientationPhoto', 404, $noPhoto);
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
