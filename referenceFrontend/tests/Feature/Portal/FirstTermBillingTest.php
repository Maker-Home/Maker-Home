<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * A membership whose first term waits for the course its plan names, on the member's Billing page and the page
 * that cancels it (docs/design.md MEM-24, D312): the card says when the first term starts in the place of the
 * day it is paid through, Switch plan is drawn disabled with the words that say when it can be pressed, nothing
 * is said to be due until the term starts, and canceling says the term starts that day.
 */
final class FirstTermBillingTest extends PortalTestCase
{
    public function test_the_billing_card_says_when_the_first_term_starts_and_switch_plan_waits_for_it(): void
    {
        $this->signInAsMember([], [self::waiting()]);
        $this->givePaymentsReads();

        $this->get('/portal/payments')->assertOk()
            ->assertSee('<dt class="col-5">First term</dt>', false)
            ->assertSee('data-testid="membershipFirstTerm">Starts when you complete Sample orientation, or on '.CarbonImmutable::now('UTC')->modify('+50 days')->format('j M Y').' at the latest</dd>', false)
            ->assertDontSee('data-testid="membershipPaidThrough"', false)
            ->assertSee('disabled title="Once your first term has started" data-testid="changePlanLink">Switch plan', false)
            ->assertSee('data-testid="paymentsNoNextCharge">Nothing is due until your first term starts.</p>', false)
            ->assertSee('data-testid="cancelMembershipLink"', false);
    }

    public function test_the_cancel_page_says_the_first_term_starts_today(): void
    {
        $this->signInAsMember([], [self::waiting()]);
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/recurringItems', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/plans/'.A::id('plan'), 200, ['id' => A::id('plan'), 'etag' => '"rcf821743f5eba36cba4fbcbe89dc97f7"', 'name' => 'Sample plan', 'price' => ['amount' => 2500, 'currency' => 'USD'], 'term' => 'monthly',
            'peopleCovered' => 1, 'gracePeriodSeconds' => 604800, 'firstTermStartsAfterCourse' => self::waiting()['firstTermStartsAfterCourse'], 'needsApproval' => false, 'publicCanBuy' => true, 'description' => null,
            'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT, 'areas' => [], 'hours' => []]);
        $ends = CarbonImmutable::now('UTC')->addMonthNoOverflow()->subDay()->format('j M Y');

        $this->get('/portal/membership/cancel')->assertOk()->assertSeeText('Your first term starts today, and your membership ends on '.$ends.'. You will not be charged again.');
    }

    /**
     * A membership in good standing whose first term waits for the sample orientation.
     *
     * @return array<string, mixed>
     */
    private static function waiting(): array
    {
        return [
            'paidThrough' => null,
            'firstTermStartsAfterCourse' => ['id' => A::id('orientation'), 'etag' => '"r350b2c0d4deeb08ae6ca12a5fc98299c"', 'name' => 'Sample orientation'],
            'firstTermStartsBy' => self::day('+50 days'),
        ] + self::membershipAnswer('good');
    }
}
