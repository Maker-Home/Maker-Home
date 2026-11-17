<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Services\Admin\Reauthentications;
use App\Support\Admin\MembershipWords;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\ServiceAnswers as S;

/**
 * The admin's services pages (docs/design.md SVC-1 to SVC-12, W-20 to W-24), with the client faked: the
 * Services page with each service's prices and free units, the form that adds and changes one, a service's
 * units with who holds each, the form that adds and changes a unit, a unit's page with retiring it and
 * confirming it was emptied, who holds what with its filters, one holding with ending it, giving a person a
 * service from their page, the person's page's part, each refusal in the API's words, and the menu entry,
 * which a role without the permissions is not shown.
 */
final class ServicesScreensTest extends AdminScreenTestCase
{
    public function test_the_list_shows_each_services_prices_and_free_units_and_offers_what_a_manager_may_do(): void
    {
        $this->signInHolding(['money.service.manage', 'members.serviceUnit.view', 'members.serviceHolding.list']);
        $this->api->answer('GET', '/api/v1/services', 200, A::list([
            S::service('tote', 'Storage tote'),
            S::service('pallet', 'Pallet space', ['numbered' => false, 'units' => null, 'freeUnits' => null, 'takenBy' => 'adminsAssign', 'offered' => false,
                'terms' => [S::term('palletY', 'yearly', 12000), S::term('palletM', 'monthly', 1500, false)]]),
        ]));

        $page = $this->get('/admin/services');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Services');
        $page->assertSeeInOrder(['Name', 'Price', 'Who takes it', 'Grace period', 'Units', 'Offered']);
        $page->assertSeeInOrder(['Storage tote', '$5.00 a month, or $50.00 a year', 'Members take it themselves', '14 days', 'data-testid="serviceFree" data-label="Units">3 of 10 free<', 'data-testid="serviceOffered" data-label="Offered">Yes<', 'Edit', 'Units'], false);
        $page->assertSeeInOrder(['Pallet space', '$120.00 a year', 'Only an admin assigns it', 'data-testid="serviceFree" data-label="Units">Not numbered<', 'data-testid="serviceOffered" data-label="Offered">No<'], false);
        $page->assertDontSee('$15.00 a month');
        $page->assertSee('href="http://localhost/admin/services/new" data-mh-modal', false)->assertSee('href="http://localhost/admin/services/holdings"', false);
        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-testid="serviceUnits"'), 'Only a service with numbered units has units.');
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/services'), 'The page makes one call.');
    }

    public function test_a_person_who_may_only_see_units_is_offered_nothing_to_change(): void
    {
        $this->signInHolding(['members.serviceUnit.view']);
        $this->api->answer('GET', '/api/v1/services', 200, A::list([S::service('tote', 'Storage tote')]));

        $page = $this->get('/admin/services');

        self::assertMenuOffers($page, 'Services');
        $page->assertSee('data-testid="serviceUnits"', false);
        foreach (['addService', 'changeService', 'whoHoldsWhat'] as $testid) {
            $page->assertDontSee('data-testid="'.$testid.'"', false);
        }
    }

    public function test_a_role_without_any_of_the_services_permissions_is_shown_no_entry(): void
    {
        $this->signInHolding(['members.person.list']);
        $this->api->answer('GET', '/api/v1/agreements', 200, A::list([]));

        $page = $this->get('/admin/agreements');

        self::assertMenuOffers($page, 'Home');
        self::assertMenuLacks($page, 'Services');
    }

    public function test_a_refused_list_is_shown_in_the_apis_words(): void
    {
        $this->signInHolding(['money.service.manage']);
        $this->api->answer('GET', '/api/v1/services', 503, A::refusal('unavailable', 'The member system is not answering. Try again in a minute.'));

        $this->get('/admin/services')->assertSee('The member system is not answering. Try again in a minute.')->assertDontSee('A developer\'s message the page never shows.');
    }

    public function test_adding_a_service_sends_each_price_given_in_cents_and_the_grace_in_seconds(): void
    {
        $this->signInHolding(['money.service.manage']);

        $form = $this->get('/admin/services/new');

        self::assertAdminPage($form);
        $form->assertSeeInOrder(['Add a service', 'Name', 'Price by the month', 'Price by the year', 'Currency', 'Who takes it', 'Grace period, in days', 'It hands out numbered units', 'It can be taken now', 'Add the service']);
        $form->assertSee('value="membersInGoodStanding" required checked', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/services'), 'A new one asks nothing.');
        $this->api->answer('POST', '/api/v1/services', 201, S::service('tote', 'Storage tote'));

        $this->post('/admin/services', ['name' => 'Storage tote', 'price' => ['monthly' => '', 'yearly' => '50'], 'currency' => 'usd', 'takenBy' => 'membersInGoodStanding',
            'gracePeriodDays' => '14', 'numbered' => '1', 'offered' => '1'])->assertRedirect('/admin/services');

        $this->assertSame(['name' => 'Storage tote', 'terms' => [['term' => 'yearly', 'price' => ['amount' => 5000, 'currency' => 'USD']]], 'numbered' => true,
            'takenBy' => 'membersInGoodStanding', 'gracePeriodSeconds' => 14 * 86400, 'offered' => true], $this->api->callsTo('POST', '/api/v1/services')[0]['body']);
        $this->assertSame('Storage tote was added. Add its units next.', session('admin.done'));
    }

    public function test_a_service_with_no_price_or_a_price_that_is_not_one_is_not_sent(): void
    {
        $this->signInHolding(['money.service.manage']);
        $fields = ['name' => 'Storage tote', 'currency' => 'USD', 'takenBy' => 'membersInGoodStanding', 'gracePeriodDays' => '14'];

        $this->assertBackWithRefusal($this->post('/admin/services', [...$fields, 'price' => ['monthly' => '', 'yearly' => '']]), '/admin/services/new',
            'Some of what you entered is not right.', 'service-price-monthly');
        $this->assertBackWithRefusal($this->post('/admin/services', [...$fields, 'price' => ['monthly' => '5.001']]), '/admin/services/new',
            'Some of what you entered is not right.', 'service-price-monthly');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/services'));
    }

    public function test_a_refused_service_goes_back_to_its_form_in_the_apis_words(): void
    {
        $this->signInHolding(['money.service.manage']);
        $this->api->answer('POST', '/api/v1/services', 422, A::refusal('currencyRefused', 'This is not in the currency the organization charges in.', ['terms' => 'Not the currency.']));

        $this->assertBackWithRefusal($this->post('/admin/services', ['name' => 'Tote', 'price' => ['monthly' => '5'], 'currency' => 'EUR', 'takenBy' => 'membersInGoodStanding', 'gracePeriodDays' => '0']),
            '/admin/services/new', 'This is not in the currency the organization charges in.', 'service-price-monthly');
    }

    public function test_changing_a_service_starts_from_what_it_is_and_sends_every_term_left_with_a_price(): void
    {
        $this->signInHolding(['money.service.manage']);
        $toteId = A::id('tote');
        $this->api->answer('GET', '/api/v1/services/'.$toteId, 200, S::service('tote', 'Storage tote'));

        $form = $this->get('/admin/services/'.$toteId.'/change');

        self::assertAdminPage($form);
        $form->assertSee('Edit Storage tote')->assertSee('value="5.00"', false)->assertSee('value="50.00"', false)->assertSee('value="USD"', false)->assertSee('value="14"', false);
        $form->assertDontSee('name="numbered"', false);
        $this->api->answer('PATCH', '/api/v1/services/'.$toteId, 200, S::service('tote', 'Storage tote'));
        $this->patch('/admin/services/'.$toteId, ['name' => 'Storage tote', 'price' => ['monthly' => '6', 'yearly' => ''], 'currency' => 'USD', 'takenBy' => 'adminsAssign', 'gracePeriodDays' => '7'])
            ->assertRedirect('/admin/services');

        $this->assertSame(['name' => 'Storage tote', 'terms' => [['term' => 'monthly', 'price' => ['amount' => 600, 'currency' => 'USD']]], 'takenBy' => 'adminsAssign',
            'gracePeriodSeconds' => 7 * 86400, 'offered' => false], $this->api->callsTo('PATCH', '/api/v1/services/'.$toteId)[0]['body']);
        $this->assertSame('Storage tote was changed.', session('admin.done'));
    }

    public function test_the_units_page_names_who_holds_each_unit_from_the_services_holdings(): void
    {
        $this->signInHolding(['members.serviceUnit.view', 'members.serviceUnit.manage', 'members.serviceHolding.list']);
        $toteId = A::id('tote');
        $this->api->answer('GET', '/api/v1/services/'.$toteId, 200, S::service('tote', 'Storage tote'));
        $this->api->answer('GET', '/api/v1/services/'.$toteId.'/units', 200, A::list([
            S::unit('unit', 'tote', ['held' => true]),
            S::unit('free', 'tote', ['number' => '15']),
            S::unit('gone', 'tote', ['number' => '9', 'retiredAt' => A::MOMENT]),
        ]));
        $this->api->answer('GET', '/api/v1/serviceHoldings', 200, A::list([S::holding('old', 'past', 'Earlier Holder', ['state' => 'ended', 'unitReleasedAt' => A::MOMENT])], 'next'));
        $this->api->answer('GET', '/api/v1/serviceHoldings', 200, A::list([S::holding('holding', 'member', 'Sample Member')]));

        $page = $this->get('/admin/services/'.$toteId.'/units');

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Units of Storage tote', '3 of 10 free', 'Add a unit']);
        $page->assertSeeInOrder(['data-testid="unitNumber">14<', 'Rack B', 'data-testid="unitStatus">Held<', 'data-testid="unitHolder">Sample Member<', 'Active', 'data-testid="changeUnit"',
            'data-testid="unitNumber">15<', 'data-testid="unitStatus">Free<', 'data-testid="unitNumber">9<', 'data-testid="unitStatus">Deleted<'], false);
        $page->assertDontSee('Earlier Holder');
        $this->assertSame(2, substr_count((string) $page->getContent(), 'data-testid="changeUnit"'), 'A retired unit is not changed.');
        $calls = $this->api->callsTo('GET', '/api/v1/serviceHoldings');
        $this->assertCount(2, $calls, 'The holdings are read to the end of their pages.');
        $this->assertSame(['serviceId' => $toteId, 'limit' => '200'], $calls[0]['query']);
        $this->assertSame('next', $calls[1]['query']['cursor'] ?? null);
    }

    public function test_a_person_who_may_not_list_holdings_sees_the_units_without_their_holders(): void
    {
        $this->signInHolding(['members.serviceUnit.view']);
        $toteId = A::id('tote');
        $this->api->answer('GET', '/api/v1/services/'.$toteId, 200, S::service('tote', 'Storage tote'));
        $this->api->answer('GET', '/api/v1/services/'.$toteId.'/units', 200, A::list([S::unit('unit', 'tote', ['held' => true])]));

        $page = $this->get('/admin/services/'.$toteId.'/units');

        $page->assertSee('data-testid="unitStatus">Held<', false)->assertDontSee('data-testid="unitHolder"', false)->assertDontSee('data-testid="addUnit"', false)->assertDontSee('data-testid="changeUnit"', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/serviceHoldings'));
    }

    public function test_adding_a_unit_sends_its_number_and_where_it_is(): void
    {
        $this->signInHolding(['members.serviceUnit.manage']);
        $toteId = A::id('tote');
        $this->api->answer('GET', '/api/v1/services/'.$toteId, 200, S::service('tote', 'Storage tote'));

        $form = $this->get('/admin/services/'.$toteId.'/units/new');

        self::assertAdminPage($form);
        $form->assertSeeInOrder(['Add a unit to Storage tote', 'Number', 'Location', 'Add the unit']);
        $this->api->answer('POST', '/api/v1/services/'.$toteId.'/units', 201, S::unit('unit', 'tote'));
        $this->post('/admin/services/'.$toteId.'/units', ['number' => '14', 'location' => 'Rack B'])->assertRedirect('/admin/services/'.$toteId.'/units');
        $this->assertSame(['number' => '14', 'location' => 'Rack B'], $this->api->callsTo('POST', '/api/v1/services/'.$toteId.'/units')[0]['body']);
        $this->assertSame('Unit 14 was added. It is free.', session('admin.done'));
    }

    public function test_a_number_another_unit_has_goes_back_to_the_form_in_the_apis_words(): void
    {
        $this->signInHolding(['members.serviceUnit.manage']);
        $toteId = A::id('tote');
        $this->api->answer('GET', '/api/v1/services/'.$toteId, 200, S::service('tote', 'Storage tote'));
        $this->api->answer('POST', '/api/v1/services/'.$toteId.'/units', 409, A::refusal('unitNumberTaken', 'Another unit of this service is numbered 14 already.', ['number' => 'Taken.']));
        $this->assertBackWithRefusal($this->post('/admin/services/'.$toteId.'/units', ['number' => '14', 'location' => 'Rack B']), '/admin/services/'.$toteId.'/units/new',
            'Another unit of this service is numbered 14 already.', 'unit-number');
    }

    public function test_changing_a_unit_starts_from_it_and_goes_back_to_its_services_units(): void
    {
        $this->signInHolding(['members.serviceUnit.manage']);
        $unitId = A::id('unit');
        $this->api->answer('GET', '/api/v1/serviceUnits/'.$unitId, 200, ['unit' => S::unit('unit', 'tote'), 'holding' => null, 'paid' => false]);

        $this->get('/admin/services/units/'.$unitId.'/change')->assertSee('Edit unit 14')->assertSee('value="Rack B"', false);
        $this->api->answer('PATCH', '/api/v1/serviceUnits/'.$unitId, 200, S::unit('unit', 'tote', ['location' => 'Rack C']));
        $this->patch('/admin/services/units/'.$unitId, ['number' => '14', 'location' => 'Rack C'])->assertRedirect('/admin/services/'.A::id('tote').'/units');

        $this->assertSame(['number' => '14', 'location' => 'Rack C'], $this->api->callsTo('PATCH', '/api/v1/serviceUnits/'.$unitId)[0]['body']);
    }

    public function test_a_units_page_says_whose_it_is_and_whether_it_is_paid_and_offers_emptying_once_its_holding_has_ended(): void
    {
        $this->signInHolding(['members.serviceUnit.view', 'members.serviceUnit.manage']);
        $unitId = A::id('unit');
        $expired = S::holding('holding', 'member', 'Sample Member', ['state' => 'expired', 'nextDueOn' => null]);
        $this->api->answer('GET', '/api/v1/serviceUnits/'.$unitId, 200, ['unit' => S::unit('unit', 'tote', ['held' => true]), 'holding' => $expired, 'paid' => false]);

        $page = $this->get('/admin/services/units/'.$unitId);

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Unit 14', 'Rack B', 'data-testid="unitState">Held<', 'data-testid="unitHolder"', 'Sample Member', 'Storage tote</a>, Expired', 'data-testid="unitPaid">No<'], false);
        $page->assertSee('data-testid="confirmEmpty"', false)->assertDontSee('data-testid="retireUnit"', false);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/serviceUnits/'.$unitId), 'The page makes one call.');
        $this->assertSame(1, preg_match('/name="idempotencyKey" value="([0-9a-f]{32})"/', (string) $page->getContent(), $found));
        $key = $found[1] ?? '';

        $this->api->answer('POST', '/api/v1/serviceUnits/'.$unitId.'/releases', 200, ['unit' => S::unit('unit', 'tote'), 'holding' => null, 'paid' => false]);
        $this->post('/admin/services/units/'.$unitId.'/releases', ['idempotencyKey' => $key])->assertRedirect('/admin/services/units/'.$unitId);

        $this->assertSame($key, $this->api->callsTo('POST', '/api/v1/serviceUnits/'.$unitId.'/releases')[0]['headers']['Idempotency-Key']);
        $this->assertSame('Unit 14 is free again.', session('admin.done'));
    }

    public function test_a_unit_still_held_by_a_running_holding_is_not_offered_to_empty_and_its_refusal_is_shown(): void
    {
        $this->signInHolding(['members.serviceUnit.manage']);
        $unitId = A::id('unit');
        $read = ['unit' => S::unit('unit', 'tote', ['held' => true]), 'holding' => S::holding('holding', 'member', 'Sample Member'), 'paid' => true];
        $this->api->answer('GET', '/api/v1/serviceUnits/'.$unitId, 200, $read);

        $this->get('/admin/services/units/'.$unitId)->assertSee('Yes, through '.MembershipWords::day(S::day('+16 days')))->assertDontSee('data-testid="confirmEmpty"', false);

        $this->api->answer('POST', '/api/v1/serviceUnits/'.$unitId.'/releases', 409, A::refusal('holdingStillRuns', 'This unit\'s holding still runs, so it is found empty only once the holding has ended or expired.'));
        $this->api->answer('GET', '/api/v1/serviceUnits/'.$unitId, 200, $read);
        $this->assertBackWithRefusal($this->post('/admin/services/units/'.$unitId.'/releases', ['idempotencyKey' => str_repeat('ab', 16)]), '/admin/services/units/'.$unitId,
            'This unit\'s holding still runs, so it is found empty only once the holding has ended or expired.');
    }

    public function test_retiring_a_free_unit_goes_back_to_the_units(): void
    {
        $this->signInHolding(['members.serviceUnit.manage']);
        $unitId = A::id('unit');
        $this->api->answer('GET', '/api/v1/serviceUnits/'.$unitId, 200, ['unit' => S::unit('unit', 'tote'), 'holding' => null, 'paid' => false]);

        $this->get('/admin/services/units/'.$unitId)->assertSee('data-testid="retireUnit"', false)->assertSee('data-testid="unitState">Free<', false);
        $this->api->answer('DELETE', '/api/v1/serviceUnits/'.$unitId, 200, S::unit('unit', 'tote', ['retiredAt' => A::MOMENT]));
        $this->delete('/admin/services/units/'.$unitId)->assertRedirect('/admin/services/'.A::id('tote').'/units');
        $this->assertSame('Unit 14 was deleted. It is not given out again.', session('admin.done'));
    }

    public function test_retiring_a_held_unit_is_refused_in_the_apis_words(): void
    {
        $this->signInHolding(['members.serviceUnit.manage']);
        $unitId = A::id('unit');
        $this->api->answer('DELETE', '/api/v1/serviceUnits/'.$unitId, 409, A::refusal('unitHeld', 'This unit is held, so it is deleted only once it is given up and found empty.'));
        $this->api->answer('GET', '/api/v1/serviceUnits/'.$unitId, 200, ['unit' => S::unit('unit', 'tote'), 'holding' => null, 'paid' => false]);
        $this->assertBackWithRefusal($this->delete('/admin/services/units/'.$unitId), '/admin/services/units/'.$unitId, 'This unit is held, so it is deleted only once it is given up and found empty.');
    }

    public function test_who_holds_what_lists_each_holding_and_sends_the_filters_chosen(): void
    {
        $this->signInHolding(['members.serviceHolding.list']);
        $toteId = A::id('tote');
        $this->api->answer('GET', '/api/v1/services', 200, A::list([S::service('tote', 'Storage tote')]));
        $this->api->answer('GET', '/api/v1/serviceHoldings', 200, A::list([
            S::holding('holding', 'member', 'Sample Member'),
            S::holding('late', 'other', 'Other Member', ['state' => 'grace', 'nextDueOn' => null, 'endingAskedAt' => A::MOMENT]),
        ]));

        $page = $this->get('/admin/services/holdings?serviceId='.$toteId.'&state=active');

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Who holds what', 'Assigned to', 'Service', 'Unit', 'Status', 'Paid through', 'Next']);
        $page->assertSeeInOrder(['Sample Member', 'Storage tote', '14, Rack B', 'Active', MembershipWords::day(S::day('+16 days')), 'Next charged on '.MembershipWords::day(S::day('+17 days'))]);
        $page->assertSeeInOrder(['Other Member', 'Payment late', 'Ends after '.MembershipWords::day(S::day('+16 days'))]);
        $page->assertSee('<option value="'.$toteId.'" selected>', false)->assertSee('<option value="active" selected>', false);
        $this->assertSame(['serviceId' => $toteId, 'state' => 'active'], $this->api->callsTo('GET', '/api/v1/serviceHoldings')[0]['query']);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/services'), 'Two calls: the services for the filter and the holdings.');
    }

    public function test_a_holding_names_who_holds_it_and_ending_it_says_until_when(): void
    {
        $this->signInHolding(['members.serviceHolding.view', 'members.serviceHolding.take']);
        $holdingId = A::id('holding');
        $holding = S::holding('holding', 'member', 'Sample Member', ['payer' => A::personSummary('payer', 'Paying Member'), 'assignedWithoutCharge' => true, 'assignmentReason' => 'A thank you for the open house.']);
        $this->api->answer('GET', '/api/v1/serviceHoldings/'.$holdingId, 200, $holding);

        $page = $this->get('/admin/services/holdings/'.$holdingId);

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Storage tote', 'Assigned to', 'Sample Member', 'Paid for by', 'Paying Member', 'Charged', 'Every month', 'Unit', '14, Rack B', 'Status', 'Active',
            'Given without charge', 'A thank you for the open house.', 'End it']);
        $page->assertDontSee('data-testid="confirmEmpty"', false);
        $this->api->answer('PUT', '/api/v1/serviceHoldings/'.$holdingId.'/ending', 200, [...$holding, 'endingAskedAt' => A::MOMENT, 'nextDueOn' => null]);

        $this->put('/admin/services/holdings/'.$holdingId.'/ending')->assertRedirect('/admin/services/holdings/'.$holdingId);

        $this->assertSame('Storage tote renews no more. It runs until '.MembershipWords::day(S::day('+16 days')).'.', session('admin.done'));
    }

    public function test_an_ended_holding_whose_unit_was_not_emptied_offers_emptying_and_comes_back_to_the_holding(): void
    {
        $this->signInHolding(['members.serviceHolding.view', 'members.serviceHolding.take', 'members.serviceUnit.manage']);
        $holdingId = A::id('holding');
        $this->api->answer('GET', '/api/v1/serviceHoldings/'.$holdingId, 200, S::holding('holding', 'member', 'Sample Member', ['state' => 'ended', 'nextDueOn' => null, 'endingAskedAt' => A::MOMENT]));

        $page = $this->get('/admin/services/holdings/'.$holdingId);

        $page->assertSee('data-testid="confirmEmpty"', false)->assertDontSee('data-testid="endHolding"', false)->assertSee('Not charged again');
        $page->assertSee('name="fromHolding" value="'.$holdingId.'"', false);
        $this->api->answer('POST', '/api/v1/serviceUnits/'.A::id('unit').'/releases', 200, ['unit' => S::unit('unit', 'tote'), 'holding' => null, 'paid' => false]);
        $this->post('/admin/services/units/'.A::id('unit').'/releases', ['idempotencyKey' => str_repeat('cd', 16), 'fromHolding' => $holdingId])
            ->assertRedirect('/admin/services/holdings/'.$holdingId);
    }

    public function test_a_holding_of_someone_the_admin_may_not_see_is_answered_as_one_that_does_not_exist(): void
    {
        $this->signInHolding(['members.serviceHolding.view']);
        $holdingId = A::id('holding');
        $this->api->answer('GET', '/api/v1/serviceHoldings/'.$holdingId, 404, A::refusal('notFound', 'There is no such holding.'));

        $this->get('/admin/services/holdings/'.$holdingId)->assertSee('There is no such holding.');
    }

    public function test_giving_a_person_a_service_offers_each_price_and_says_where_no_unit_is_free(): void
    {
        $this->signInHolding(['members.serviceHolding.assign', 'members.person.view']);
        $personId = A::id('member');
        $this->api->answer('GET', '/api/v1/people/'.$personId, 200, A::person('member', 'Sample Member'));
        $this->api->answer('GET', '/api/v1/services', 200, A::list([
            S::service('tote', 'Storage tote'),
            S::service('pallet', 'Pallet space', ['freeUnits' => 0, 'terms' => [S::term('palletY', 'yearly', 12000)]]),
            S::service('locker', 'Retired service', ['offered' => false]),
        ]));

        $form = $this->get('/admin/people/'.$personId.'/services/new');

        self::assertAdminPage($form);
        $form->assertSeeInOrder(['Assign a service', 'For Sample Member', 'Storage tote', '$5.00 a month', '$50.00 a year', 'Pallet space', 'Every unit of this service is taken.',
            'Give the first payment without charge', 'Reason for assigning it without charge', 'Assign it']);
        $form->assertDontSee('Retired service')->assertDontSee('value="'.A::id('palletY').'"', false);
        $form->assertSee('value="'.A::id('toteY').'"', false);
    }

    public function test_giving_a_service_asks_the_reauthentication_and_sends_the_term_once_with_the_reason_where_it_is_free(): void
    {
        $this->signInHolding(['members.serviceHolding.assign', 'members.person.view']);
        $personId = A::id('member');
        $form = '/admin/people/'.$personId.'/services/new';
        $action = '/admin/people/'.$personId.'/services';
        $key = str_repeat('ef', 16);
        $reason = 'Keeps the class materials for the shop.';
        $words = 'Give Storage tote to Sample Member without charge.';
        $taken = ['holding' => S::holding('holding', 'member', 'Sample Member', ['assignedWithoutCharge' => true, 'assignmentReason' => $reason]), 'charge' => null];
        $this->api->answer('POST', '/api/v1/serviceHoldings', 403, A::refusal('reauthenticationNeeded', 'Confirm it is you first.'));
        $this->api->answer('POST', '/api/v1/serviceHoldings', 202, $taken);
        $this->api->answer('POST', '/api/v1/frontendReauthentications', 200, ['action' => $words] + A::begunReauthentication());
        $this->api->answer('POST', '/api/v1/frontendReauthentications/'.A::id('reauthentication').'/answers', 204, null);
        $this->api->answer('GET', '/api/v1/people/'.$personId, 200, A::person('member', 'Sample Member'));
        $this->api->answer('GET', '/api/v1/services', 200, A::list([S::service('tote', 'Storage tote')]));

        $first = $this->from($form)->post($action, ['serviceTermId' => A::id('toteM'), 'withoutCharge' => '1', 'reason' => $reason, 'idempotencyKey' => $key]);

        $first->assertRedirect($form);
        $begun = $this->api->callsTo('POST', '/api/v1/frontendReauthentications');
        $this->assertCount(1, $begun, 'Giving a service asks the reauthentication.');
        $this->assertSame(['operationId' => 'assignService', 'pathParameters' => []], $begun[0]['body']);
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/serviceHoldings'), 'Nothing is given before the reauthentication.');
        $this->get($form)->assertSee('data-testid="confirmDialog"', false)->assertSee($words);
        $dialog = session(Reauthentications::DIALOG_KEY);
        $this->assertIsArray($dialog);
        $this->assertSame($action, $dialog['sendTo']);
        $this->assertStringNotContainsString($reason, (string) json_encode($dialog), 'What was typed is never in the dialog.');

        $again = $this->from($form)->post($action, [Reauthentications::STATE_FIELD => $dialog['state'], Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456']);

        $again->assertRedirect('/admin/people/'.$personId);
        $calls = $this->api->callsTo('POST', '/api/v1/serviceHoldings');
        $this->assertCount(2, $calls, 'The term is sent once after the reauthentication.');
        $this->assertSame(['personId' => $personId, 'serviceTermId' => A::id('toteM'), 'withoutCharge' => true, 'reason' => $reason], $calls[1]['body']);
        $this->assertSame($key, $calls[1]['headers']['Idempotency-Key'], 'The sending after the reauthentication carries the same key.');
        $this->assertSame('Storage tote was given to Sample Member. Their unit is 14, Rack B.', session('admin.done'));
    }

    public function test_a_charged_service_given_sends_no_reason(): void
    {
        $this->signInHolding(['members.serviceHolding.assign', 'members.person.view']);
        $personId = A::id('member');
        $this->api->answer('POST', '/api/v1/serviceHoldings', 202, ['holding' => S::holding('holding', 'member', 'Sample Member'), 'charge' => S::charge('ordered', 'member')]);

        $this->post('/admin/people/'.$personId.'/services', ['serviceTermId' => A::id('toteM'), 'reason' => 'Left over', 'idempotencyKey' => str_repeat('ab', 16)])->assertRedirect('/admin/people/'.$personId);
        $this->assertSame(['personId' => $personId, 'serviceTermId' => A::id('toteM'), 'withoutCharge' => false], $this->api->callsTo('POST', '/api/v1/serviceHoldings')[0]['body']);
        $this->assertStringEndsWith('The saved card of the person who pays for them is being charged.', (string) session('admin.done'));
    }

    public function test_a_refused_gift_goes_back_to_the_form_in_the_apis_words(): void
    {
        $this->signInHolding(['members.serviceHolding.assign', 'members.person.view']);
        $personId = A::id('member');
        $this->api->answer('POST', '/api/v1/serviceHoldings', 409, A::refusal('noUnitFree', 'Every unit of this service is taken.'));
        $this->api->answer('GET', '/api/v1/people/'.$personId, 200, A::person('member', 'Sample Member'));
        $this->api->answer('GET', '/api/v1/services', 200, A::list([S::service('tote', 'Storage tote')]));
        $this->assertBackWithRefusal($this->post('/admin/people/'.$personId.'/services', ['serviceTermId' => A::id('toteM'), 'idempotencyKey' => str_repeat('cd', 16)]),
            '/admin/people/'.$personId.'/services/new', 'Every unit of this service is taken.');
    }
}
