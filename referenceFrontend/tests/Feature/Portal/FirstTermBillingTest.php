<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\ApiClient\Membership;
use App\Http\Controllers\Portal\Membership\CancelMembership;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * A membership whose first term waits for the program its plan names, pending until it starts, on the member's
 * home, Billing page and the page that cancels it (docs/design.md MEM-24, D312): the home and the card say when
 * the membership starts, with the limit's day where one is set, Switch plan is drawn disabled with the words that
 * say when it can be pressed, nothing is said to be due until the term starts, and canceling says the membership
 * ends now and what was paid goes back.
 */
final class FirstTermBillingTest extends PortalTestCase
{
    public function test_the_billing_card_says_when_the_membership_starts_and_switch_plan_waits_for_it(): void
    {
        $this->signInAsMember([], [self::waiting()]);
        $this->givePaymentsReads();

        $this->get('/portal/payments')->assertOk()
            ->assertSee('data-testid="membershipStanding">Your membership starts when you complete Sample orientation, or on '.CarbonImmutable::now('UTC')->modify('+50 days')->format('j M Y').' at the latest.</p>', false)
            ->assertDontSee('data-testid="membershipPaidThrough"', false)
            ->assertSee('disabled title="Once your first term has started" data-testid="changePlanLink">Switch plan', false)
            ->assertSee('data-testid="paymentsNoNextCharge">Nothing is due until your first term starts.</p>', false)
            ->assertSee('data-testid="cancelMembershipLink"', false);
    }

    public function test_the_home_says_when_the_membership_starts_and_with_no_limit_names_the_program_alone(): void
    {
        $this->signInAsMember([], [['firstTermStartsBy' => null] + self::waiting()]);

        $this->get('/portal')->assertOk()
            ->assertSee('data-testid="standingWords">Your membership starts when you complete Sample orientation.</p>', false);
    }

    public function test_the_cancel_page_says_the_membership_ends_now_and_the_payment_goes_back(): void
    {
        $this->signInAsMember([], [self::waiting()]);
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/recurringItems', 200, A::list([]));

        $this->get('/portal/membership/cancel')->assertOk()
            ->assertSeeText('Your membership ends now, and what you paid for it is refunded to the payment method you used. What can\'t go back that way is added to your credit. You will not be charged again.')
            ->assertDontSeeText('Until then you can keep your membership after all');
    }

    public function test_after_the_press_the_page_says_each_amount_as_the_server_answered(): void
    {
        $answered = Membership::fromArray(['status' => 'ended', 'givenBack' => ['amount' => 2000, 'currency' => 'USD'], 'heldAsCredit' => ['amount' => 500, 'currency' => 'USD']] + self::waiting());

        $this->assertSame('$20.00 is being refunded to the payment method you used. $5.00 was added to your credit. It shows on your Billing page.', CancelMembership::refundLine($answered));
        $this->assertNull(CancelMembership::refundLine(Membership::fromArray(self::membershipResponse('good'))));
    }

    /**
     * A membership pending while its first term waits for the sample orientation.
     *
     * @return array<string, mixed>
     */
    private static function waiting(): array
    {
        return [
            'paidThrough' => null,
            'firstTermStartsAfterProgram' => ['id' => A::id('orientation'), 'etag' => '"r350b2c0d4deeb08ae6ca12a5fc98299c"', 'name' => 'Sample orientation'],
            'firstTermStartsBy' => self::day('+50 days'),
        ] + self::membershipResponse('pending');
    }
}
