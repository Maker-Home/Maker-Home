<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Support\Admin\MembershipWords;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The member's Change plan (docs/design.md MEM-7, PAY-39, PAY-40, PAY-41), with the client faked: Manage
 * membership offers it for a membership that renews and is paid up; the plans, the plan they are on left out;
 * the review, with what is charged today and its two lines, or the day the plan changes with nothing charged,
 * and the next renewal; Confirm, sent once with its key, leading to the payment's page or back to Manage
 * membership; the payment's outcome; a change that waits, with Keep current plan for one scheduled; and the
 * Payments page's line for a scheduled plan.
 */
final class PlanChangeTest extends PortalTestCase
{
    /** The membership's id, as membershipAnswer('good') names it. */
    private const string MEMBERSHIP = 'membershipgood';

    /**
     * A money answer.
     *
     * @param  int  $amount  Minor units.
     * @return array{amount: int, currency: string}
     */
    private static function money(int $amount): array
    {
        return ['amount' => $amount, 'currency' => 'USD'];
    }

    /**
     * A plan, as listPlans gives it.
     *
     * @param  string  $word  Its id's word.
     * @param  string  $name  Its name.
     * @param  int  $price  Its price.
     * @return array<string, mixed>
     */
    private static function plan(string $word, string $name, int $price): array
    {
        return ['id' => A::id($word), 'name' => $name, 'price' => self::money($price), 'term' => 'monthly', 'peopleCovered' => 1, 'gracePeriodSeconds' => 604800,
            'needsApproval' => false, 'publicCanBuy' => true, 'description' => null, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT];
    }

    /**
     * A change of plan, as the API answers it.
     *
     * @param  string  $state  Where it stands.
     * @param  ?string  $chargeId  Its charge.
     * @return array<string, mixed>
     */
    private static function change(string $state, ?string $chargeId = null): array
    {
        return ['id' => A::id('planchange'), 'membershipId' => A::id(self::MEMBERSHIP), 'fromPlan' => ['id' => A::id('plan'), 'name' => 'Sample plan'],
            'toPlan' => ['id' => A::id('family'), 'name' => 'Family'], 'state' => $state, 'effectiveOn' => $state === 'scheduled' ? self::day('+21 days') : self::day('+0 days'),
            'invoiceId' => $chargeId === null ? null : A::id('invoice'), 'chargeId' => $chargeId, 'createdAt' => A::MOMENT];
    }

    /**
     * A preview, at once with its two lines or on the next billing day.
     *
     * @param  bool  $now  Whether it takes effect now.
     * @return array<string, mixed>
     */
    private static function preview(bool $now): array
    {
        $line = static fn (string $type, string $words, int $amount): array => ['type' => $type, 'forId' => A::id(self::MEMBERSHIP), 'words' => $words, 'listPrice' => self::money($amount),
            'adjustments' => [], 'beforeTax' => self::money($amount), 'taxes' => [], 'total' => self::money($amount)];

        return ['fromPlan' => ['id' => A::id('plan'), 'name' => 'Sample plan'], 'toPlan' => ['id' => A::id('family'), 'name' => 'Family'], 'takesEffect' => $now ? 'now' : 'renewal',
            'effectiveOn' => $now ? self::day('+0 days') : self::day('+21 days'),
            'price' => $now ? ['lines' => [$line('planChangeCredit', 'Unused days of Sample plan, 20 of 30 days', -1667), $line('planChangeCharge', 'Family, 20 of 30 days', 2467)],
                'beforeTax' => self::money(800), 'tax' => self::money(0), 'total' => self::money(800)] : null,
            'renewalOn' => self::day('+21 days'), 'renewalPrice' => self::money(4000)];
    }

    /**
     * A charge, as readCharge answers it.
     *
     * @param  string  $state  Its state.
     * @return array<string, mixed>
     */
    private static function charge(string $state): array
    {
        return ['id' => A::id('charge'), 'payer' => A::personSummary('signedIn', 'Sample Member'), 'state' => $state, 'amount' => self::money(800),
            'description' => 'Change of plan to Family', 'lines' => [], 'paymentMethodId' => null, 'orderedAt' => A::MOMENT, 'settledAt' => null,
            'paymentId' => null, 'failureReason' => $state === 'failed' ? 'neverWorks' : null, 'orderedByPersonId' => null, 'purchaseId' => null];
    }

    /**
     * The membership's path at the API.
     */
    private static function api(): string
    {
        return '/api/v1/memberships/'.A::id(self::MEMBERSHIP);
    }

    public function test_manage_membership_offers_change_plan_and_the_plans_leave_out_the_one_they_are_on(): void
    {
        $this->signInAsMember([], [self::membershipAnswer('good')]);
        $this->get('/portal/membership')->assertOk()->assertSee('<a class="btn btn-primary" href="http://localhost/portal/membership/plan" data-testid="changePlanLink">Change plan</a>', false);

        $this->signInAsMember([], [self::membershipAnswer('good')]);
        $this->api->answer('GET', '/api/v1/plans', 200, A::list([self::plan('plan', 'Sample plan', 2500), self::plan('family', 'Family', 4000), self::plan('student', 'Student', 1500)]));
        $page = $this->get('/portal/membership/plan');

        self::assertPortalPage($page);
        $page->assertSeeText('You are on Sample plan.')->assertSeeInOrder(['Family', '$40.00 a month', 'Upgrade', 'Student', '$15.00 a month', 'Choose'])
            ->assertSee('href="http://localhost/portal/membership/plan/'.A::id('family').'"', false)->assertDontSee('href="http://localhost/portal/membership/plan/'.A::id('plan').'"', false);
    }

    public function test_a_membership_that_is_not_paid_up_is_not_offered_change_plan(): void
    {
        $this->signInAsMember([], [self::membershipAnswer('grace')]);
        $this->get('/portal/membership')->assertOk()->assertDontSee('data-testid="changePlanLink"', false);
        $this->signInAsMember([], [self::membershipAnswer('grace')]);
        $this->get('/portal/membership/plan')->assertStatus(303)->assertRedirect('/portal/membership');
    }

    public function test_a_scheduled_change_says_so_and_offers_keep_current_plan(): void
    {
        $this->signInAsMember([], [['pendingPlanChange' => self::change('scheduled')] + self::membershipAnswer('good')]);
        $page = $this->get('/portal/membership')->assertOk();
        $page->assertSeeText('Your plan changes to Family on '.MembershipWords::day(self::day('+21 days')).'.')->assertDontSee('data-testid="changePlanLink"', false);
        $this->assertMatchesRegularExpression('#action="http://localhost/portal/memberships/'.A::id(self::MEMBERSHIP).'/planChanges/'.A::id('planchange').'" class="mb-3" data-testid="keepPlanForm">.*value="DELETE".*Keep current plan</button>#s', (string) $page->getContent());

    }

    public function test_a_change_pending_its_payment_says_so_and_offers_no_keep_current_plan(): void
    {
        $this->signInAsMember([], [['pendingPlanChange' => self::change('pending', A::id('charge'))] + self::membershipAnswer('good')]);
        $this->get('/portal/membership')->assertOk()->assertSeeText('The payment for the change to Family is being processed.')->assertDontSee('data-testid="keepPlanForm"', false);
    }

    public function test_the_review_of_a_move_up_says_what_is_paid_today_with_its_two_lines_and_writes_nothing(): void
    {
        $this->signInAsMember([], [self::membershipAnswer('good')]);
        $this->api->answer('POST', self::api().'/planChangePreviews', 200, self::preview(true));

        $page = $this->get('/portal/membership/plan/'.A::id('family'));

        self::assertPortalPage($page);
        $page->assertSeeInOrder(['Review', 'Sample plan to Family', 'You pay $8.00 today.', 'Unused days of Sample plan, 20 of 30 days', '-$16.67', 'Family, 20 of 30 days', '$24.67',
            'Total, tax included', '$8.00', 'The next renewal is on '.MembershipWords::day(self::day('+21 days')).', at $40.00 before tax.', 'Confirm', 'Cancel']);
        $this->assertSame(['planId' => A::id('family')], $this->api->callsTo('POST', self::api().'/planChangePreviews')[0]['body']);
        $this->assertSame([], $this->api->callsTo('POST', self::api().'/planChanges'), 'Opening the review changes nothing.');
        $this->assertMatchesRegularExpression('#name="effectiveOn" value="'.self::day('+0 days').'"#', (string) $page->getContent());
    }

    public function test_the_review_of_any_other_change_says_the_day_it_changes_and_that_nothing_is_charged_today(): void
    {
        $this->signInAsMember([], [self::membershipAnswer('good')]);
        $this->api->answer('POST', self::api().'/planChangePreviews', 200, self::preview(false));

        $this->get('/portal/membership/plan/'.A::id('family'))->assertOk()
            ->assertSeeText('Your plan changes on '.MembershipWords::day(self::day('+21 days')).'. Nothing is charged today.')->assertDontSee('data-testid="reviewLines"', false);
    }

    public function test_a_review_the_api_refuses_shows_its_words_and_no_confirm(): void
    {
        $this->signInAsMember([], [self::membershipAnswer('good')]);
        $this->api->answer('POST', self::api().'/planChangePreviews', 409, A::refusal('stillDependedOn', 'That plan covers 1 and this membership covers 3 people.'));

        $this->get('/portal/membership/plan/'.A::id('family'))->assertOk()->assertSeeText('That plan covers 1 and this membership covers 3 people.')->assertDontSee('data-testid="confirmPlanForm"', false);
    }

    public function test_confirming_a_move_up_sends_its_key_once_and_goes_to_the_payment_s_page(): void
    {
        $this->signInAsMember([], [self::membershipAnswer('good')]);
        $key = str_repeat('ab', 16);
        $this->api->answer('POST', self::api().'/planChanges', 202, self::change('pending', A::id('charge')));

        $this->post('/portal/memberships/'.A::id(self::MEMBERSHIP).'/planChanges', ['idempotencyKey' => $key, 'planId' => A::id('family'), 'effectiveOn' => self::day('+0 days')])
            ->assertStatus(303)->assertRedirect('/portal/membership/charges/'.A::id('charge'));
        $sent = $this->api->callsTo('POST', self::api().'/planChanges')[0];
        $this->assertSame(['planId' => A::id('family'), 'effectiveOn' => self::day('+0 days')], $sent['body']);
        $this->assertSame($key, $sent['headers']['Idempotency-Key']);
    }

    public function test_the_payment_s_page_says_the_plan_once_it_went_through(): void
    {
        $this->signInAsMember([], [self::membershipAnswer('good', 'Family')]);
        $this->api->answer('GET', '/api/v1/charges/'.A::id('charge'), 200, self::charge('succeeded'));
        $page = $this->get('/portal/membership/charges/'.A::id('charge'));
        self::assertPortalPage($page);
        $page->assertSeeText('Your plan is now Family.');
    }

    public function test_a_declined_payment_says_the_plan_has_not_changed(): void
    {
        $this->signInAsMember([], [self::membershipAnswer('good')]);
        $this->api->answer('GET', '/api/v1/charges/'.A::id('charge'), 200, self::charge('failed'));

        $this->get('/portal/membership/charges/'.A::id('charge'))->assertOk()->assertSeeText('Your card was declined. Your plan has not changed.')->assertDontSee('neverWorks');
    }

    public function test_confirming_a_scheduled_change_goes_back_and_a_refusal_goes_back_to_the_review(): void
    {
        $this->signInAsMember([], [self::membershipAnswer('good')]);
        $this->api->answer('POST', self::api().'/planChanges', 202, self::change('scheduled'));
        $this->api->answer('POST', self::api().'/planChanges', 422, A::refusal('noSavedMethod', 'There is no saved payment method to charge.'));
        $send = ['idempotencyKey' => str_repeat('cd', 16), 'planId' => A::id('family'), 'effectiveOn' => self::day('+21 days')];

        $this->post('/portal/memberships/'.A::id(self::MEMBERSHIP).'/planChanges', $send)->assertRedirect('http://localhost/portal/membership')
            ->assertSessionHas('admin.done', 'Your plan changes to Family on '.MembershipWords::day(self::day('+21 days')).'. Nothing is charged today.');
        $this->post('/portal/memberships/'.A::id(self::MEMBERSHIP).'/planChanges', $send)->assertRedirect('http://localhost/portal/membership/plan/'.A::id('family'));
    }

    public function test_keep_current_plan_removes_the_scheduled_change(): void
    {
        $this->signInAsMember([], [self::membershipAnswer('good')]);
        $this->api->answer('DELETE', self::api().'/planChanges/'.A::id('planchange'), 200, self::membershipAnswer('good'));

        $this->delete('/portal/memberships/'.A::id(self::MEMBERSHIP).'/planChanges/'.A::id('planchange'))->assertRedirect('http://localhost/portal/membership')
            ->assertSessionHas('admin.done', 'Your plan stays Sample plan.');
        $this->assertCount(1, $this->api->callsTo('DELETE', self::api().'/planChanges/'.A::id('planchange')));
    }
}
