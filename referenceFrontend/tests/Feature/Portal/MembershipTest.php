<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Payments\ShowPayments;
use App\Http\Middleware\AnswerModal;
use Carbon\CarbonImmutable;
use Illuminate\Http\Response;
use Illuminate\Testing\TestResponse;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The member's membership (docs/design.md MEM-9, POR-6), with the client faked: the card on the Billing page
 * with the membership's standing, plan and last day, and what it offers in each state; the page that says what
 * canceling means, with the day it would end and the extra services still held; the press that cancels and
 * the one that keeps, each with the API's refusal in its own words on the Billing page.
 */
final class MembershipTest extends PortalTestCase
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

    /**
     * The membership's cancel at the API.
     */
    private static function cancellation(): string
    {
        return '/api/v1/memberships/'.A::id('membershipgood').'/cancel';
    }

    /**
     * The membership's reactivate at the API: a canceled membership kept.
     */
    private static function reactivation(): string
    {
        return '/api/v1/memberships/'.A::id('membershipgood').'/reactivate';
    }

    /**
     * A day in words, some time from today, as the pages write it.
     *
     * @param  string  $relative  How far from today.
     */
    private static function words(string $relative): string
    {
        return CarbonImmutable::now('UTC')->modify($relative)->format('j M Y');
    }

    /**
     * The membership canceled, as the API answers it.
     *
     * @return array<string, mixed>
     */
    private static function canceled(): array
    {
        return ['endsOn' => self::day('+20 days'), 'canceledAt' => A::MOMENT] + self::membershipAnswer('good');
    }

    /**
     * One extra service the person holds.
     *
     * @return array<string, mixed>
     */
    private function holding(): array
    {
        return ['id' => A::id('holding'), 'etag' => '"rf2017fcb86fcbb0598fbbcde75e18123"', 'holder' => A::personSummary('signedIn', 'Sample Member'), 'payer' => null, 'item' => ['id' => A::id('service'), 'etag' => '"rd2134842e1b3d3c8768be843c26bbdfe"', 'name' => 'Sample storage', 'donation' => false],
            'term' => 'monthly', 'amount' => ['amount' => 700, 'currency' => 'USD'], 'unit' => ['id' => A::id('unit'), 'etag' => '"rce2b458066db4f735b98ef96642eabef"', 'number' => 'T-12', 'location' => 'the sample rack'],
            'state' => 'active', 'startedOn' => self::day('-10 days'), 'paidThrough' => self::day('+20 days'), 'nextDueOn' => self::day('+21 days'),
            'endingAskedAt' => null, 'unitReleasedAt' => null, 'unitReleaseNote' => null, 'billedBy' => 'here', 'assignedWithoutCharge' => false, 'assignmentReason' => null,
            'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT, 'includedWith' => null, 'graceEndsOn' => self::day('+34 days'), 'renewable' => false];
    }

    /**
     * The invoice for the first term, owed on in full, as the ledger gives it.
     *
     * @return array<string, mixed>
     */
    private static function firstTerm(): array
    {
        $money = static fn (int $amount): array => ['amount' => $amount, 'currency' => 'USD'];

        return [
            'id' => A::id('invoice'),
            'etag' => '"r1379a02f87e6661a6d37bfea39e0f17b"', 'reference' => 'INV-7Q2M', 'payer' => A::personSummary('signedIn', 'Sample Member'), 'reassigned' => false, 'type' => 'joining',
            'state' => 'open', 'reason' => null, 'raisedAt' => A::MOMENT, 'dueOn' => self::day('+0 days'), 'overdue' => false,
            'lines' => [[
                'id' => A::id('line'),
                'etag' => '"r3db9f5f80637557677372e9953918a67"', 'type' => 'membershipTerm', 'forId' => A::id('membershippending'), 'words' => 'Sample plan, first term', 'amount' => $money(2500),
                'priceChanges' => [], 'taxes' => [], 'termStartsOn' => null, 'termEndsOn' => null, 'total' => $money(2500), 'adjusted' => $money(0),
                'adjustments' => [], 'paid' => $money(0), 'refunded' => $money(0), 'owed' => $money(2500), 'state' => 'open',
            ]],
            'total' => $money(2500), 'tax' => $money(0), 'paid' => $money(0), 'owed' => $money(2500), 'payments' => [], 'broughtByImport' => false, 'checkoutUse' => 'singlePayments',
            'raisedByPersonId' => null,
        ];
    }

    public function test_payments_shows_a_membership_that_renews_with_its_last_paid_day_and_leads_to_cancel_it_above_the_payments(): void
    {
        $this->signInAsMember([], [self::membershipAnswer('good', 'Sample monthly')]);

        $page = $this->get('/portal/payments');

        self::assertPortalPage($page);
        $this->assertStringContainsString('<span class="nav-link-title">Billing</span>', self::barOf($page), 'The member\'s menu offers the page.');
        $this->assertStringNotContainsString('<span class="nav-link-title">Membership</span>', self::barOf($page), 'The member\'s menu has no entry of its own for the membership.');
        $page->assertSeeInOrder(['data-testid="membership"', 'data-testid="paymentsOwed"', 'data-testid="paymentsToPay"'], false);
        $page->assertSeeText('Your membership is in good standing.')->assertSeeText('Sample monthly')->assertSeeText('Paid through')->assertSeeText(self::words('+20 days'))
            ->assertSee('<a class="btn btn-danger" href="http://localhost/portal/membership/cancel" data-testid="cancelMembershipLink">Cancel membership</a>', false)
            ->assertDontSee('data-testid="keepMembershipForm"', false);
    }

    public function test_a_canceled_membership_says_when_it_ends_and_offers_to_keep_it_and_not_to_cancel_again(): void
    {
        $this->signInAsMember([], [self::canceled()]);

        $page = $this->get('/portal/payments')->assertOk();

        $page->assertSeeText('Your membership is canceled. It ends on '.self::words('+20 days').', and you will not be charged again.')
            ->assertDontSee('data-testid="cancelMembershipLink"', false);
        $this->assertMatchesRegularExpression('#action="http://localhost/portal/memberships/'.A::id('membershipgood').'/cancellation" data-testid="keepMembershipForm" data-mh-target="'.ShowPayments::MEMBERSHIP.'">.*value="DELETE".*Keep membership</button>#s', (string) $page->getContent());
    }

    public function test_a_sponsored_one_offers_nothing_and_has_no_cancel_page(): void
    {
        $this->signInAsMember([], [['assignedWithoutCharge' => true] + self::membershipAnswer('good')]);
        $page = $this->get('/portal/payments')->assertOk()->assertSeeText('Your membership is in good standing.')
            ->assertDontSee('data-testid="cancelMembershipLink"', false)->assertDontSee('data-testid="membershipPay"', false)->assertDontSee('data-testid="changePlanLink"', false);
        $this->assertStringNotContainsString('admin', strtolower(self::cardOf($page)), 'No sentence says who gave it.');
        $this->signInAsMember([], [['assignedWithoutCharge' => true] + self::membershipAnswer('good')]);
        $this->get('/portal/membership/cancel')->assertStatus(303)->assertRedirect('/portal/payments');
    }

    public function test_one_whose_first_term_is_unpaid_offers_no_button_in_its_card_and_its_invoice_is_paid_from_to_pay(): void
    {
        $this->signInAsMember([], [['startedOn' => null, 'paidThrough' => null] + self::membershipAnswer('pending')]);
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/invoices', 200, A::list([self::firstTerm()]));

        $page = $this->get('/portal/payments')->assertOk()->assertSeeText('Your membership has not started yet.')
            ->assertSee('data-testid="payWithNewCardForm"', false);
        $card = self::cardOf($page);
        $this->assertStringContainsString('data-testid="membershipStanding"', $card, 'The card read is the membership\'s.');
        $this->assertSame(0, substr_count($card, 'class="btn'), 'The card offers no button: To pay does.');
        $this->assertStringNotContainsString('admin', strtolower($card), 'No sentence says who assigned it.');
    }

    public function test_a_pending_one_that_has_started_may_be_canceled(): void
    {
        $this->signInAsMember([], [self::membershipAnswer('pending')]);

        $card = self::cardOf($this->get('/portal/payments')->assertOk());

        $this->assertSame(1, substr_count($card, 'class="btn'), 'Cancel membership is the one button.');
        $this->assertStringContainsString('data-testid="cancelMembershipLink"', $card);
    }

    public function test_a_sponsored_one_whose_first_term_has_not_started_offers_no_button(): void
    {
        $this->signInAsMember([], [['startedOn' => null, 'paidThrough' => null, 'assignedWithoutCharge' => true] + self::membershipAnswer('pending')]);

        $card = self::cardOf($this->get('/portal/payments')->assertOk());

        $this->assertStringContainsString('Your membership has not started yet.', $card, 'The card read is the membership\'s.');
        $this->assertSame(0, substr_count($card, 'class="btn'));
    }

    /**
     * The membership's card of the page, from its start to its end.
     *
     * @param  TestResponse<Response>  $page  The page.
     */
    private static function cardOf(TestResponse $page): string
    {
        $content = (string) $page->getContent();
        $start = strpos($content, 'data-testid="membership"');
        self::assertNotFalse($start, 'The page has the membership\'s card.');

        return substr($content, $start, (int) strpos($content, '</section>', $start) - $start);
    }

    public function test_one_that_lapsed_offers_to_join_again(): void
    {
        $this->signInAsMember([], [self::membershipAnswer('lapsed')]);

        $this->get('/portal/payments')->assertOk()->assertSee('data-testid="membershipJoin">Join again</a>', false)->assertDontSee('data-testid="cancelMembershipLink"', false);
    }

    public function test_a_person_with_none_is_offered_to_become_a_member(): void
    {
        $this->signInAsMember(['standing' => null, 'plan' => null, 'paidThrough' => null], []);

        $this->get('/portal/payments')->assertOk()->assertSeeText('You have no membership.')->assertSee('data-testid="membershipJoin">Become a member</a>', false);
    }

    public function test_the_cancel_page_says_the_last_paid_day_and_what_is_still_held_before_anything_is_done(): void
    {
        $this->signInAsMember([], [self::membershipAnswer('good')]);
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/recurringItems', 200, A::list([$this->holding()]));

        $page = $this->get('/portal/membership/cancel');

        self::assertPortalPage($page);
        $page->assertSeeText('Your membership will end on '.self::words('+20 days').'. You will not be charged again.')
            ->assertSeeText('Sample storage, T-12 at the sample rack')
            ->assertSee('<a class="btn btn-link" href="http://localhost/portal/payments" data-testid="keepMembershipLink">Keep membership</a>', false);
        $this->assertMatchesRegularExpression('#action="http://localhost/portal/memberships/'.A::id('membershipgood').'/cancellation" data-testid="cancelMembershipForm" data-mh-page>.*value="PUT".*Cancel membership</button>#s', (string) $page->getContent());
        $this->assertSame([], $this->api->callsTo('POST', self::cancellation()), 'Opening the page cancels nothing.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.$this->personId.'/recurringItems'), 'The extra services come with the record.');
    }

    public function test_canceled_in_grace_it_ends_today(): void
    {
        $this->signInAsMember([], [['paidThrough' => self::day('-3 days')] + self::membershipAnswer('grace')]);
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/recurringItems', 200, A::list([]));

        $this->get('/portal/membership/cancel')->assertOk()->assertSeeText('Your membership will end on today. You will not be charged again.')->assertDontSee('data-testid="cancelHoldings"', false);
    }

    public function test_canceling_sends_it_once_and_says_the_day_it_ends(): void
    {
        $this->signInAsMember([], [self::membershipAnswer('good')]);
        $this->api->answer('POST', self::cancellation(), 200, self::canceled());

        $this->put('/portal/memberships/'.A::id('membershipgood').'/cancellation', ['etag' => '"rTestTag"'])->assertStatus(303)->assertRedirect('/portal/payments');

        $this->assertCount(1, $this->api->callsTo('POST', self::cancellation()));
        $this->signInAsMember([], [self::canceled()]);
        $this->get('/portal/payments')->assertSeeText('Your membership is canceled. It ends on '.self::words('+20 days').', and you will not be charged again.');
    }

    public function test_keeping_one_that_has_ended_shows_the_servers_words(): void
    {
        $this->signInAsMember([], [self::canceled()]);
        $this->api->answer('POST', self::reactivation(), 409, A::refusal('membershipEnded', 'This membership has ended, so it can no longer be kept. To come back, join again.'));

        $this->call('DELETE', '/portal/memberships/'.A::id('membershipgood').'/cancellation', ['etag' => '"rTestTag"', 'from' => 'payments'], [], [], InPlace::pressed(ShowPayments::MEMBERSHIP, url('/portal/payments')))
            ->assertRedirect('/portal/payments');

        $this->assertCount(1, $this->api->callsTo('POST', self::reactivation()));
        $this->signInAsMember([], [self::canceled()]);
        $html = (string) $this->get('/portal/payments', InPlace::read(ShowPayments::MEMBERSHIP))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#data-testid="membershipRefused">.*?This membership has ended, so it can no longer be kept\. To come back, join again\.#s', InPlace::part($html, 'membershipCard'));
    }

    public function test_keep_membership_on_billing_acts_in_place_redrawing_the_card_and_what_you_owe_saying_so(): void
    {
        $this->signInAsMember([], [self::canceled()]);
        $this->api->answer('POST', self::reactivation(), 200, self::membershipAnswer('good'));

        $this->call('DELETE', '/portal/memberships/'.A::id('membershipgood').'/cancellation', ['etag' => '"rTestTag"', 'from' => 'payments'], [], [], InPlace::pressed(ShowPayments::MEMBERSHIP, url('/portal/payments')))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, url('/portal/payments'));
        $this->drawAfresh();
        $this->signInAsMember([], [self::membershipAnswer('good')]);
        $html = (string) $this->get('/portal/payments', InPlace::read(ShowPayments::MEMBERSHIP))->assertOk()->getContent();

        $parts = InPlace::parts($html, ShowPayments::MEMBERSHIP);
        $this->assertStringNotContainsString('data-testid="keepMembershipForm"', $parts['membershipCard']);
        $this->assertStringNotContainsString('data-testid="paymentsCanceled"', $parts['paymentsOwedCard']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">Your membership is kept. It renews as before.</div>', $html);
    }

    public function test_the_membership_has_no_page_of_its_own(): void
    {
        $this->signInAsMember([], [self::membershipAnswer('good')]);

        $this->get('/portal/membership')->assertNotFound();
    }

    public function test_the_pages_ask_a_sign_in(): void
    {
        $this->get('/portal/payments')->assertRedirect();
        $this->get('/portal/membership/cancel')->assertRedirect();
        $this->put('/portal/memberships/'.A::id('membershipgood').'/cancellation')->assertRedirect();
        $this->assertSame([], $this->api->callsTo('POST', self::cancellation()));
    }
}
