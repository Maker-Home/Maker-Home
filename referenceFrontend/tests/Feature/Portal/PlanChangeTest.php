<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Payments\ShowPayments;
use App\Http\Middleware\RespondToModal;
use App\Support\Admin\MembershipWords;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The member's Change plan (docs/design.md MEM-7, PAY-39, PAY-40, D306), with the client faked: the membership's
 * card on Billing offers it for a membership that renews and is paid up; the plans, only the dearer ones and the
 * yearly ones where they pay monthly, each with Upgrade, and the sentence that says how to move to a
 * lower-priced plan; the review, with what is charged today and its two lines, or that nothing is charged for a
 * plan of the same price, and the next renewal, or for a change the API holds for the end of a free term its day
 * and that nothing is due, with no line; Confirm, sent once with its key, leading to the payment's page or
 * back to Billing; the payment's outcome; and a change scheduled, which offers Cancel change to the person the
 * membership is theirs to change, and disabled to anyone else.
 */
final class PlanChangeTest extends PortalTestCase
{
    /**
     * Give what the Billing page reads beside the record.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->givePaymentsReads();
    }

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
     * @param  string  $term  Monthly or yearly.
     * @return array<string, mixed>
     */
    private static function plan(string $word, string $name, int $price, string $term = 'monthly'): array
    {
        return ['id' => A::id($word), 'etag' => '"rcf821743f5eba36cba4fbcbe89dc97f7"', 'name' => $name, 'price' => self::money($price), 'term' => $term, 'peopleCovered' => 1, 'gracePeriodSeconds' => 604800,
            'firstTermStartsAfterProgram' => null, 'needsApproval' => false, 'publicCanBuy' => true, 'description' => null, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT, 'areas' => [], 'hours' => []];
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
        return ['id' => A::id('planchange'), 'etag' => '"r9b8eecd85221a09236fbc592fa6ba04e"', 'membershipId' => A::id(self::MEMBERSHIP), 'fromPlan' => ['id' => A::id('plan'), 'etag' => '"r5af079727dd1ff49a34f9e53d18f454f"', 'name' => 'Sample plan'],
            'toPlan' => ['id' => A::id('family'), 'etag' => '"ra14c2acf9613fc023616a4e584dfe51a"', 'name' => 'Family'], 'state' => $state, 'effectiveOn' => $state === 'scheduled' ? self::day('+21 days') : self::day('+0 days'),
            'invoiceId' => $chargeId === null ? null : A::id('invoice'), 'chargeId' => $chargeId, 'refundOrderId' => null, 'createdAt' => A::MOMENT];
    }

    /**
     * A preview of a change made at once, with its two lines: a move up, or to a plan of the same price.
     *
     * @param  bool  $up  Whether it is a move up, which charges; the same price charges nothing.
     * @return array<string, mixed>
     */
    private static function preview(bool $up): array
    {
        $line = static fn (string $type, string $words, int $amount): array => ['type' => $type, 'forId' => A::id(self::MEMBERSHIP), 'words' => $words, 'listPrice' => self::money($amount),
            'adjustments' => [], 'beforeTax' => self::money($amount), 'taxes' => [], 'total' => self::money($amount)];
        $charge = $up ? 2467 : 1667;

        return ['fromPlan' => ['id' => A::id('plan'), 'etag' => '"r5af079727dd1ff49a34f9e53d18f454f"', 'name' => 'Sample plan'], 'toPlan' => ['id' => A::id('family'), 'etag' => '"ra14c2acf9613fc023616a4e584dfe51a"', 'name' => 'Family'], 'direction' => $up ? 'up' : 'same', 'takesEffect' => 'now',
            'effectiveOn' => self::day('+0 days'),
            'price' => ['lines' => [$line('planChangeCredit', 'Unused days of Sample plan, 20 of 30 days', -1667), $line('planChangeCharge', 'Family, 20 of 30 days', $charge)],
                'beforeTax' => self::money($charge - 1667), 'tax' => self::money(0), 'total' => self::money($charge - 1667)],
            'atTermEnd' => null, 'now' => null, 'renewalOn' => self::day('+21 days'), 'renewalPrice' => self::money($up ? 4000 : 2500),
            'creditApplied' => self::money(0), 'amountDue' => self::money(max(0, $charge - 1667))];
    }

    /**
     * A charge, as readCharge answers it.
     *
     * @param  string  $state  Its state.
     * @return array<string, mixed>
     */
    private static function charge(string $state): array
    {
        return ['id' => A::id('charge'), 'etag' => '"rac36fc248a7155e26b1737db9baf428f"', 'payer' => A::personSummary('signedIn', 'Sample Member'), 'stuck' => false, 'state' => $state, 'amount' => self::money(800),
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

    public function test_payments_offers_change_plan_and_the_plans_are_only_the_upgrades(): void
    {
        $this->signInAsMember([], [self::membershipResponse('good')]);
        $this->get('/portal/payments')->assertOk()->assertSee('<a class="btn btn-primary" href="http://localhost/portal/membership/plan" data-testid="changePlanLink">Switch plan</a>', false);

        $this->signInAsMember([], [self::membershipResponse('good')]);
        $this->api->respond('GET', '/api/v1/plans', 200, A::list([self::plan('plan', 'Sample plan', 2500), self::plan('family', 'Family', 4000), self::plan('student', 'Student', 1500),
            self::plan('yearly', 'Yearly', 24000, 'yearly'), self::plan('same', 'Same price', 2500)]));
        $page = $this->get('/portal/membership/plan');

        self::assertPortalPage($page);
        $page->assertSeeText('You are on Sample plan.')->assertSeeInOrder(['Family', '$40.00 a month', 'Upgrade', 'Yearly', 'Upgrade', 'To move to a lower-priced plan, contact us.'])
            ->assertSee('href="http://localhost/portal/membership/plan/'.A::id('family').'"', false)->assertSee('href="http://localhost/portal/membership/plan/'.A::id('yearly').'"', false)
            ->assertDontSee('href="http://localhost/portal/membership/plan/'.A::id('plan').'"', false)->assertDontSee('href="http://localhost/portal/membership/plan/'.A::id('student').'"', false)
            ->assertDontSee('href="http://localhost/portal/membership/plan/'.A::id('same').'"', false)->assertDontSee('Choose');
    }

    public function test_a_membership_that_is_not_paid_up_is_not_offered_change_plan(): void
    {
        $this->signInAsMember([], [self::membershipResponse('grace')]);
        $this->get('/portal/payments')->assertOk()->assertDontSee('data-testid="changePlanLink"', false);
        $this->signInAsMember([], [self::membershipResponse('grace')]);
        $this->get('/portal/membership/plan')->assertStatus(303)->assertRedirect('/portal/payments');
    }

    public function test_a_change_scheduled_says_its_day_and_cancel_change_removes_it_in_place_with_a_refusal_in_the_servers_words(): void
    {
        $this->signInAsMember([], [['pendingPlanChange' => self::change('scheduled')] + self::membershipResponse('good')]);
        $page = $this->get('/portal/payments')->assertOk();
        $remove = '/portal/memberships/'.A::id(self::MEMBERSHIP).'/plan-changes/'.A::id('planchange').'/remove';
        $page->assertSeeText('Your plan changes to Family on '.MembershipWords::day(self::day('+21 days')).'.')->assertDontSee('data-testid="changePlanLink"', false)
            ->assertSee('<summary class="btn btn-outline-primary">Cancel change</summary>', false)
            ->assertSee('action="http://localhost'.$remove.'" data-mh-target="'.ShowPayments::MEMBERSHIP.'"', false);
        $this->drawAfresh();
        $this->api->respond('DELETE', self::api().'/planChanges/'.A::id('planchange'), 200, self::membershipResponse('good'));

        $this->call('POST', $remove, [], [], [], InPlace::pressed(ShowPayments::MEMBERSHIP, url('/portal/payments')))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost/portal/payments');
        $this->drawAfresh();
        $this->givePaymentsReads();
        $this->signInAsMember([], [self::membershipResponse('good')]);
        $html = (string) $this->get('/portal/payments', InPlace::read(ShowPayments::MEMBERSHIP))->assertOk()->getContent();
        $this->assertStringNotContainsString('data-testid="done"', $html);
        $this->assertStringNotContainsString('Cancel change', InPlace::parts($html, ShowPayments::MEMBERSHIP)['membershipCard']);

        $this->drawAfresh();
        $this->api->respond('DELETE', self::api().'/planChanges/'.A::id('planchange'), 409, A::refusal('membershipEnded', 'This membership has ended, so its plan is not changed. To come back, join again.'));
        $this->call('POST', $remove, [], [], [], InPlace::pressed(ShowPayments::MEMBERSHIP, url('/portal/payments')))->assertRedirect('http://localhost/portal/payments');
        $this->drawAfresh();
        $this->givePaymentsReads();
        $this->signInAsMember([], [['pendingPlanChange' => self::change('scheduled')] + self::membershipResponse('good')]);
        $html = (string) $this->get('/portal/payments', InPlace::read(ShowPayments::MEMBERSHIP))->assertOk()->getContent();
        $this->assertStringContainsString('This membership has ended, so its plan is not changed. To come back, join again.', InPlace::parts($html, ShowPayments::MEMBERSHIP)['membershipCard']);
    }

    public function test_cancel_change_is_drawn_disabled_for_a_person_the_membership_is_not_theirs_to_change(): void
    {
        $theirs = ['person' => A::personSummary('payer', 'Sample Payer'), 'pendingPlanChange' => self::change('scheduled')] + self::membershipResponse('good');
        $this->signInAsMember([], [$theirs]);
        $html = (string) $this->get('/portal/payments')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<button type="button" class="btn btn-outline-secondary" disabled title="[^"]+" data-testid="cancelPlanChange">Cancel change#', $html);
        $this->assertStringNotContainsString('/plan-changes/'.A::id('planchange').'/remove', $html);
    }

    public function test_a_change_pending_its_payment_says_so(): void
    {
        $this->signInAsMember([], [['pendingPlanChange' => self::change('pending', A::id('charge'))] + self::membershipResponse('good')]);
        $this->get('/portal/payments')->assertOk()->assertSeeText('The payment for the change to Family is being processed.');
    }

    public function test_the_review_of_a_move_up_says_what_is_paid_today_with_its_two_lines_and_writes_nothing(): void
    {
        $this->signInAsMember([], [self::membershipResponse('good')]);
        $this->api->respond('POST', self::api().'/planChanges/preview', 200, self::preview(true));

        $page = $this->get('/portal/membership/plan/'.A::id('family'));

        self::assertPortalPage($page);
        $page->assertSeeInOrder(['Review', 'Sample plan to Family', 'You pay $8.00 today.', 'Unused days of Sample plan, 20 of 30 days', '-$16.67', 'Family, 20 of 30 days', '$24.67',
            'Total, tax included', '$8.00', 'The next renewal is on '.MembershipWords::day(self::day('+21 days')).', at $40.00 before tax.', 'Confirm', 'Cancel']);
        $this->assertSame(['planId' => A::id('family')], $this->api->callsTo('POST', self::api().'/planChanges/preview')[0]['body']);
        $this->assertSame([], $this->api->callsTo('POST', self::api().'/planChanges'), 'Opening the review changes nothing.');
        $this->assertMatchesRegularExpression('#name="effectiveOn" value="'.self::day('+0 days').'"#', (string) $page->getContent());
        $page->assertSee('name="shownTotal" value="800 USD"', false);
        $page->assertSee('data-testid="confirmPlanForm" data-mh-page>', false);
    }

    public function test_the_review_with_credit_shows_it_below_the_total_and_confirm_carries_what_is_due(): void
    {
        $this->signInAsMember([], [self::membershipResponse('good')]);
        $this->api->respond('POST', self::api().'/planChanges/preview', 200, ['creditApplied' => self::money(300), 'amountDue' => self::money(500)] + self::preview(true));

        $this->get('/portal/membership/plan/'.A::id('family'))->assertSeeInOrder(['You pay $5.00 today.', 'Total, tax included', '$8.00', 'Credit', '−$3.00', 'You pay', '$5.00', 'name="shownTotal" value="500 USD"'], false);
    }

    public function test_the_review_of_a_plan_of_the_same_price_says_nothing_is_charged(): void
    {
        $this->signInAsMember([], [self::membershipResponse('good')]);
        $this->api->respond('POST', self::api().'/planChanges/preview', 200, self::preview(false));

        $this->get('/portal/membership/plan/'.A::id('family'))->assertOk()
            ->assertSeeText('Your plan changes today. Nothing is charged.')->assertDontSee('Charged to your saved card');
    }

    public function test_the_review_of_a_change_the_api_holds_for_the_end_of_a_free_term_says_its_day_and_nothing_due_with_no_line(): void
    {
        $this->signInAsMember([], [self::membershipResponse('good')]);
        $this->api->respond('POST', self::api().'/planChanges/preview', 200, ['takesEffect' => 'termEnd', 'effectiveOn' => self::day('+21 days'), 'atTermEnd' => self::day('+21 days'),
            'price' => ['lines' => [], 'beforeTax' => self::money(0), 'tax' => self::money(0), 'total' => self::money(0)], 'amountDue' => self::money(0)] + self::preview(true));

        $page = $this->get('/portal/membership/plan/'.A::id('family'))->assertOk();

        $page->assertSeeInOrder(['Sample plan to Family', 'The change takes effect on '.MembershipWords::day(self::day('+21 days')).'. Nothing is due now.', 'Confirm'])
            ->assertDontSee('data-testid="reviewLines"', false)->assertDontSee('Total, tax included')->assertDontSee('data-testid="reviewRenewal"', false)->assertDontSee('$')
            ->assertSee('name="effectiveOn" value="'.self::day('+21 days').'"', false)->assertSee('name="shownTotal" value="0 USD"', false);
    }

    public function test_a_review_the_api_refuses_shows_its_words_and_no_confirm(): void
    {
        $this->signInAsMember([], [self::membershipResponse('good')]);
        $this->api->respond('POST', self::api().'/planChanges/preview', 409, A::refusal('stillDependedOn', 'That plan covers 1 and this membership covers 3 people.'));
        $this->api->respond('POST', self::api().'/planChanges/preview', 403, A::refusal('permissionMissing', 'You do not have permission to do that.'));

        $this->get('/portal/membership/plan/'.A::id('family'))->assertOk()->assertSeeText('That plan covers 1 and this membership covers 3 people.')->assertDontSee('data-testid="confirmPlanForm"', false);
        $this->signInAsMember([], [self::membershipResponse('good')]);
        $this->get('/portal/membership/plan/'.A::id('student'))->assertOk()->assertDontSee('data-testid="confirmPlanForm"', false);
    }

    public function test_confirming_a_move_up_sends_its_key_once_and_goes_to_the_payment_s_page(): void
    {
        $this->signInAsMember([], [self::membershipResponse('good')]);
        $key = str_repeat('ab', 16);
        $this->api->respond('POST', self::api().'/planChanges', 202, self::change('pending', A::id('charge')));

        $this->post('/portal/memberships/'.A::id(self::MEMBERSHIP).'/plan-changes', ['etag' => '"rTestTag"', 'idempotencyKey' => $key, 'planId' => A::id('family'), 'effectiveOn' => self::day('+0 days'), 'shownTotal' => '800 USD'])
            ->assertStatus(303)->assertRedirect('/portal/membership/charges/'.A::id('charge'));
        $sent = $this->api->callsTo('POST', self::api().'/planChanges')[0];
        $this->assertSame(['planId' => A::id('family'), 'effectiveOn' => self::day('+0 days'), 'expectedTotal' => ['amount' => 800, 'currency' => 'USD']], $sent['body']);
        $this->assertSame($key, $sent['headers']['Idempotency-Key']);
    }

    public function test_the_payment_s_page_says_the_plan_once_it_went_through(): void
    {
        $this->signInAsMember([], [self::membershipResponse('good', 'Family')]);
        $this->api->respond('GET', '/api/v1/charges/'.A::id('charge'), 200, self::charge('succeeded'));
        $page = $this->get('/portal/membership/charges/'.A::id('charge'));
        self::assertPortalPage($page);
        $page->assertSeeText('Your plan is now Family.');
    }

    public function test_a_declined_payment_says_the_plan_has_not_changed(): void
    {
        $this->signInAsMember([], [self::membershipResponse('good')]);
        $this->api->respond('GET', '/api/v1/charges/'.A::id('charge'), 200, self::charge('failed'));

        $this->get('/portal/membership/charges/'.A::id('charge'))->assertOk()->assertSeeText('Your card was declined. Your plan has not changed.')->assertDontSee('neverWorks');
    }

    public function test_confirming_a_change_that_charges_nothing_goes_back_and_a_refusal_goes_back_to_the_review(): void
    {
        $this->signInAsMember([], [self::membershipResponse('good')]);
        $this->api->respond('POST', self::api().'/planChanges', 202, self::change('applied'));
        $this->api->respond('POST', self::api().'/planChanges', 422, A::refusal('noSavedMethod', 'There is no saved payment method to charge.'));
        $send = ['idempotencyKey' => str_repeat('cd', 16), 'planId' => A::id('family'), 'effectiveOn' => self::day('+0 days'), 'shownTotal' => '0 USD'];

        $this->post('/portal/memberships/'.A::id(self::MEMBERSHIP).'/plan-changes', [...$send, 'etag' => '"rTestTag"'])->assertRedirect('http://localhost/portal/payments')
            ->assertSessionHas('admin.done', 'Plan changed');
        $this->post('/portal/memberships/'.A::id(self::MEMBERSHIP).'/plan-changes', [...$send, 'etag' => '"rTestTag"'])->assertRedirect('http://localhost/portal/membership/plan/'.A::id('family'));
    }

    public function test_a_price_changed_since_the_review_draws_the_review_again_with_the_servers_words_and_a_form_without_the_total_calls_nothing(): void
    {
        $this->signInAsMember([], [self::membershipResponse('good')]);
        $this->api->respond('POST', self::api().'/planChanges', 409, A::refusal('priceChanged', 'This costs $9.00. Check the amount and try again.'));
        $this->api->respond('POST', self::api().'/planChanges/preview', 200, self::preview(true));
        $send = ['idempotencyKey' => str_repeat('ef', 16), 'planId' => A::id('family'), 'effectiveOn' => self::day('+0 days')];
        $review = 'http://localhost/portal/membership/plan/'.A::id('family');

        $this->post('/portal/memberships/'.A::id(self::MEMBERSHIP).'/plan-changes', [...$send, 'etag' => '"rTestTag"'])->assertRedirect($review);
        $this->assertSame([], $this->api->callsTo('POST', self::api().'/planChanges'), 'A form without the total sends nothing.');

        $this->post('/portal/memberships/'.A::id(self::MEMBERSHIP).'/plan-changes', ['etag' => '"rTestTag"', ...$send, 'shownTotal' => '800 USD'])->assertRedirect($review);
        $this->get($review)->assertOk()->assertSeeInOrder(['data-code="priceChanged"', 'This costs $9.00. Check the amount and try again.', 'name="shownTotal" value="800 USD"', 'Confirm'], false);
        $this->assertCount(1, $this->api->callsTo('POST', self::api().'/planChanges/preview'), 'The review is drawn again from a fresh preview.');
    }
}
