<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Payments\ShowPayments;
use App\Http\Controllers\Portal\Store\RecurringPage;
use App\Http\Controllers\Portal\Store\ShowStore;
use App\Http\Middleware\AnswerModal;
use App\Services\Checkout\CheckoutSessions;
use App\Support\Admin\MembershipWords;
use Tests\Feature\Checkout\CheckoutTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\ItemAnswers as S;

/**
 * The member's Store where a unit is included with their plan, role or certification (docs/design.md SVC-8, SVC-11), with the client
 * faked: the page that buys says it is included and charges nothing; the card Recurring says Included, and
 * for a holding no longer included until when it is theirs, with Keep it; and Keep it, a press that charges
 * the amount the server answers or nothing, sent once with its key, the same key again after an answer whose
 * outcome is not known, followed to the charge's page as a purchase is, or back to the card redrawn in place,
 * drawn disabled where the server answers no renewal, and each refusal in the server's words.
 */
final class StoreIncludedTest extends CheckoutTestCase
{
    /** The version tag a form here is drawn with and sends back. */
    private const string TAG = '"r5d0e9f1a2b3c4d5e6f708192a3b4c5d6"';

    /**
     * The member's path at the API.
     */
    private function person(): string
    {
        return '/api/v1/people/'.$this->personId;
    }

    /**
     * The member's tote, included with the Supporting plan until that ended, now in grace.
     *
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function noLongerIncluded(array $fields = []): array
    {
        return S::holding('holding', 'signedIn', 'Sample Member', ['state' => 'grace', 'includedWith' => S::includedWithPlan('supporting', 'Supporting'), 'renewable' => true,
            'graceEndsOn' => S::day('+10 days'), 'nextDueOn' => null, ...$fields]);
    }

    /**
     * What renewing the tote now would charge the member.
     *
     * @param  int  $cents  The total.
     * @return array<string, mixed>
     */
    private static function renewal(int $cents): array
    {
        return ['startsOn' => S::day('+0 days'), 'endsOn' => S::day('+12 days'), 'total' => S::money($cents), 'charges' => $cents > 0, 'includedWith' => null, 'creditApplied' => S::money(0), 'amountDue' => S::money($cents)];
    }

    /**
     * Script the read of the tote, with what renewing it would charge.
     *
     * @param  ?array<string, mixed>  $renewal  What renewing it would charge; null for none.
     * @param  bool  $withCard  Whether a card is saved.
     * @param  array<string, mixed>  $fields  Fields of the recurring item in place of the defaults.
     */
    private function scriptHolding(?array $renewal, bool $withCard = true, array $fields = []): void
    {
        $this->api->answer('GET', '/api/v1/recurringItems/'.A::id('holding'), 200, self::noLongerIncluded(['yours' => ['mayEnd' => true, 'renewal' => $renewal], ...$fields]));
        $this->api->answer('GET', $this->person().'/paymentMethods', 200, A::list($withCard ? [$this->method()] : []));
    }

    /**
     * The member's saved card.
     *
     * @return array<string, mixed>
     */
    private function method(): array
    {
        return ['id' => A::id('method'), 'etag' => '"r89216edfb40e14624bd6dc22f7c809bf"', 'personId' => $this->personId, 'plugin' => ['id' => $this->pluginId, 'etag' => '"r05cbd28c37264b92ba145ca9625688dd"', 'name' => 'samplePay'], 'type' => 'card', 'brand' => 'Visa', 'lastFour' => '4242',
            'expiryMonth' => 8, 'expiryYear' => 2099, 'savedAt' => A::MOMENT, 'runsOutBeforeNextRenewal' => false];
    }

    /**
     * The total the modal drew, as its form carries it back.
     *
     * @param  int  $cents  The total.
     */
    private static function shown(int $cents): string
    {
        return $cents.' USD';
    }

    /**
     * Script the Store's three reads.
     *
     * @param  list<array<string, mixed>>  $recurring  The member's recurring items.
     */
    private function scriptStore(array $recurring): void
    {
        $this->api->answer('GET', $this->person().'/recurringItems', 200, A::list($recurring));
        $this->api->answer('GET', '/api/v1/items', 200, A::list([]));
        $this->api->answer('GET', $this->person().'/itemWaitlistEntries', 200, A::list([]));
    }

    /**
     * The modal's page for the tote, opened from the Store.
     */
    private static function keepPage(string $from = 'store'): string
    {
        return '/portal/store/recurring/'.A::id('holding').'/renewal?from='.$from;
    }

    /**
     * Where Keep it is sent.
     */
    private static function keepPress(): string
    {
        return '/portal/store/recurring/'.A::id('holding').'/renewals';
    }

    /**
     * The API's path that renews the tote.
     */
    private static function renewals(): string
    {
        return '/api/v1/recurringItems/'.A::id('holding').'/renew';
    }

    public function test_the_page_that_buys_says_a_unit_included_with_the_plan_charges_nothing_and_draws_nothing_of_a_card(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', '/api/v1/items/'.A::id('tote'), 200, S::item('tote', 'Storage bin'));
        $this->api->answer('POST', $this->person().'/recurringItems/previewTake', 200, ['includedWith' => S::includedWithPlan('supporting', 'Supporting')] + S::preview(0));
        $this->api->answer('GET', $this->person().'/paymentMethods', 200, A::list([]));

        $page = $this->get('/portal/store/'.A::id('tote').'/prices/'.A::id('toteM'));

        $page->assertSeeInOrder(['Storage bin', 'Included with your Supporting membership. No charge.', '>Buy</button>'], false);
        $page->assertDontSee('data-testid="buyTotal"', false)->assertDontSee('Charged now')->assertDontSee('After that')->assertDontSee('Add card')->assertDontSee('Charged to your');
    }

    public function test_the_page_that_buys_says_a_unit_included_with_a_role_or_a_certification_charges_nothing(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', '/api/v1/items/'.A::id('tote'), 200, S::item('tote', 'Storage bin'));
        $this->api->answer('POST', $this->person().'/recurringItems/previewTake', 200, ['includedWith' => S::includedWith('role', 'steward', 'Shop steward')] + S::preview(0));
        $this->api->answer('GET', '/api/v1/items/'.A::id('tote'), 200, S::item('tote', 'Storage bin'));
        $this->api->answer('POST', $this->person().'/recurringItems/previewTake', 200, ['includedWith' => S::includedWith('certification', 'laser', 'Laser cutter')] + S::preview(0));
        $this->api->fallback('GET', $this->person().'/paymentMethods', 200, A::list([]));

        $this->get('/portal/store/'.A::id('tote').'/prices/'.A::id('toteM'))->assertSee('data-testid="buyIncluded">Included with your role Shop steward. No charge.<', false);
        $this->get('/portal/store/'.A::id('tote').'/prices/'.A::id('toteM'))->assertSee('data-testid="buyIncluded">Included with your Laser cutter certification. No charge.<', false);
    }

    public function test_the_page_that_buys_without_included_with_shows_the_charge_as_before(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', '/api/v1/items/'.A::id('tote'), 200, S::item('tote', 'Storage bin'));
        $this->api->answer('POST', $this->person().'/recurringItems/previewTake', 200, S::preview(250));
        $this->api->answer('GET', $this->person().'/paymentMethods', 200, A::list([]));

        $this->get('/portal/store/'.A::id('tote').'/prices/'.A::id('toteM'))->assertSeeInOrder(['Charged now', '$2.50', 'Add card'])->assertDontSee('data-testid="buyIncluded"', false);
    }

    public function test_the_card_says_included_and_a_holding_no_longer_included_offers_keep_it(): void
    {
        $this->signInAsMember();
        $this->scriptStore([
            S::holding('included', 'signedIn', 'Sample Member', ['includedWith' => S::includedWithPlan('supporting', 'Supporting')]),
            self::noLongerIncluded(),
        ]);

        $card = InPlace::part((string) $this->get('/portal/store')->assertOk()->getContent(), RecurringPage::PART);

        $this->assertMatchesRegularExpression('#data-testid="recurringAmount" data-label="Amount">Included</td>.*?data-testid="recurringAmount" data-label="Amount">\$5\.00</td>#s', $card);
        $this->assertStringContainsString('No longer included. Yours until '.MembershipWords::day(S::day('+10 days')).'.', $card);
        $this->assertStringContainsString('href="'.url(self::keepPage()).'" data-mh-modal="" data-mh-target="'.ShowStore::RECURRING.'" data-testid="keepRecurring"', $card);
        $this->assertSame(1, substr_count($card, 'data-testid="keepRecurring"'), 'Keep it is drawn only on the row no longer included.');
    }

    public function test_the_card_on_the_billing_page_keeps_it_back_to_the_billing_page_with_its_parts(): void
    {
        $this->signInAsMember([], [self::membershipAnswer('good')]);
        $this->givePaymentsReads();
        $this->api->answer('GET', $this->person().'/recurringItems', 200, A::list([self::noLongerIncluded()]));

        $card = InPlace::part((string) $this->get('/portal/payments')->assertOk()->getContent(), RecurringPage::PART);

        $this->assertStringContainsString('href="'.url(self::keepPage('payments')).'" data-mh-modal="" data-mh-target="'.ShowPayments::RECURRING.'"', $card);
    }

    public function test_the_modal_says_the_days_and_the_amount_the_server_answers_and_a_charge_goes_to_the_charges_page(): void
    {
        $this->signInAsMember();
        $this->scriptHolding(self::renewal(250));

        $page = $this->get(self::keepPage());

        $page->assertOk()->assertSee('data-mh-modal-body', false)->assertSeeInOrder(['Storage bin',
            'Keep Storage bin 14 from '.MembershipWords::day(S::day('+0 days')).' to '.MembershipWords::day(S::day('+12 days')).'.', 'Charged to your Visa ending in 4242.', 'Keep it for $2.50</button>'], false);
        $page->assertSee('name="shownTotal" value="250 USD"', false)->assertSee('name="from" value="store"', false)->assertSee('action="'.url(self::keepPress()).'"', false);
        $this->assertSame(1, preg_match('/name="idempotencyKey" value="([0-9a-f]{32})"/', (string) $page->getContent(), $drawn), 'The form carries its own key.');
        $key = $drawn[1] ?? '';
        $this->api->answer('POST', self::renewals(), 202, ['recurringItem' => self::noLongerIncluded(), 'charge' => S::charge('ordered', 'signedIn')]);

        $this->call('POST', self::keepPress(), ['idempotencyKey' => $key, 'from' => 'store', 'shownTotal' => self::shown(250), 'etag' => self::TAG], [], [], InPlace::fromModal(url('/portal/store')))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, '/portal/store/charges/'.A::id('charge'));

        $sent = $this->api->callsTo('POST', self::renewals());
        $this->assertCount(1, $sent);
        $this->assertSame($key, $sent[0]['headers']['Idempotency-Key']);
        $this->assertSame(['expectedTotal' => ['amount' => 250, 'currency' => 'USD']], $sent[0]['body'], 'The total sent is the one drawn.');
    }

    public function test_keep_it_with_no_charge_closes_into_the_card_redrawn_with_the_day_it_is_kept_until(): void
    {
        $this->signInAsMember();
        $this->scriptHolding(['includedWith' => S::includedWithPlan('supporting', 'Supporting')] + self::renewal(0));

        $this->get(self::keepPage())->assertSee('>Keep it</button>', false)->assertDontSee('Keep it for')->assertDontSee('Charged to your')->assertSee('name="shownTotal" value="0 USD"', false);
        $this->assertSame([], $this->api->callsTo('GET', $this->person().'/paymentMethods'), 'Nothing charged, no card read.');
        $kept = S::holding('holding', 'signedIn', 'Sample Member', ['includedWith' => S::includedWithPlan('supporting', 'Supporting'), 'paidThrough' => S::day('+12 days')]);
        $this->api->answer('POST', self::renewals(), 202, ['recurringItem' => $kept, 'charge' => null]);

        $this->call('POST', self::keepPress(), ['idempotencyKey' => str_repeat('ab', 16), 'from' => 'store', 'shownTotal' => self::shown(0), 'etag' => self::TAG], [], [], InPlace::fromModal(url('/portal/store')))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, '/portal/store');
        $this->scriptStore([$kept]);
        $html = (string) $this->get('/portal/store', InPlace::read(ShowStore::RECURRING))->assertOk()->getContent();

        $card = InPlace::part($html, RecurringPage::PART);
        $this->assertStringContainsString('data-testid="recurringAmount" data-label="Amount">Included</td>', $card);
        $this->assertStringNotContainsString('data-testid="keepRecurring"', $card);
        $this->assertStringContainsString('data-mh-notice data-testid="done">Storage bin is yours until '.MembershipWords::day(S::day('+12 days')).'.', $html);
    }

    public function test_keep_it_with_credit_shows_it_below_the_total_and_carries_what_is_due(): void
    {
        $this->signInAsMember();
        $this->scriptHolding(['creditApplied' => S::money(500), 'amountDue' => S::money(1500)] + self::renewal(2000));

        $this->get(self::keepPage())->assertOk()->assertSeeInOrder(['Total', '$20.00', 'Credit', '−$5.00', 'You pay', '$15.00', 'Charged to your Visa ending in 4242.', 'name="shownTotal" value="1500 USD"', 'Keep it for $15.00'], false);
    }

    public function test_keep_it_the_credit_covers_asks_no_card_and_carries_nothing_due(): void
    {
        $this->signInAsMember();
        $this->scriptHolding(['creditApplied' => S::money(2000), 'amountDue' => S::money(0)] + self::renewal(2000), withCard: false);
        $this->get(self::keepPage())->assertOk()->assertSee('data-testid="keepForm"', false)->assertSee('name="shownTotal" value="0 USD"', false)
            ->assertDontSee('data-testid="keepNoCard"', false)->assertDontSee('data-testid="keepCard"', false);
    }

    public function test_a_free_keep_sends_a_total_of_nothing(): void
    {
        $this->signInAsMember();
        $this->api->answer('POST', self::renewals(), 202, ['recurringItem' => self::noLongerIncluded(['state' => 'active']), 'charge' => null]);

        $this->post(self::keepPress(), ['idempotencyKey' => str_repeat('ab', 16), 'from' => 'store', 'shownTotal' => self::shown(0), 'etag' => self::TAG])->assertRedirect('/portal/store');

        $this->assertSame(['expectedTotal' => ['amount' => 0, 'currency' => 'USD']], $this->api->callsTo('POST', self::renewals())[0]['body']);
    }

    public function test_a_press_that_carries_no_total_is_drawn_again_and_nothing_is_sent(): void
    {
        $this->signInAsMember();

        $this->post(self::keepPress(), ['idempotencyKey' => str_repeat('ab', 16), 'from' => 'store', 'etag' => self::TAG])->assertRedirect(self::keepPage());
        $this->post(self::keepPress(), ['idempotencyKey' => str_repeat('ab', 16), 'from' => 'store', 'shownTotal' => '2.50', 'etag' => self::TAG])->assertRedirect(self::keepPage());

        $this->assertSame([], $this->api->callsTo('POST', self::renewals()));
    }

    public function test_a_changed_price_draws_the_modal_again_from_a_fresh_read_with_the_servers_words(): void
    {
        $this->signInAsMember();
        $changed = A::refusal('priceChanged', 'This costs $3.00. Check the amount and try again.');
        $changed['error']['total'] = S::money(300);
        $this->api->answer('POST', self::renewals(), 409, $changed);

        $this->call('POST', self::keepPress(), ['idempotencyKey' => str_repeat('ab', 16), 'from' => 'store', 'shownTotal' => self::shown(250), 'etag' => self::TAG], [], [], InPlace::fromModal(url('/portal/store')))
            ->assertRedirect(self::keepPage());
        $this->scriptHolding(self::renewal(300));
        $page = $this->get(self::keepPage());

        $page->assertSeeInOrder(['data-mh-modal-refusal', 'This costs $3.00. Check the amount and try again.', 'Keep it for $3.00</button>'], false)->assertSee('name="shownTotal" value="300 USD"', false);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/recurringItems/'.A::id('holding')), 'The modal reads the recurring item again.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/charges/'.A::id('charge')));
    }

    public function test_a_member_with_no_saved_card_saves_one_from_the_modal_and_comes_back_to_the_page_of_the_card(): void
    {
        $this->signInAsMember();
        $this->scriptHolding(self::renewal(250), false);

        $page = $this->get(self::keepPage('payments'));

        $page->assertSee('You have no saved card. Save one, then come back here.')->assertSee('for $2.50.')->assertDontSee('Keep it for')
            ->assertSee('action="'.url('/portal/store/recurring/'.A::id('holding').'/methodSaves').'"', false)->assertSee('data-mh-page data-testid="keepSaveCardForm"', false);
        $this->api->answer('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
        $this->api->answer('POST', $this->person().'/paymentMethods/save', 201, $this->started(true, 0));

        $this->post('/portal/store/recurring/'.A::id('holding').'/methodSaves', ['idempotencyKey' => str_repeat('ab', 16), 'from' => 'payments'])->assertRedirect('/checkout/'.$this->checkoutId);

        $kept = session(CheckoutSessions::SESSION);
        $this->assertIsArray($kept);
        $this->assertSame('/portal/payments', $kept[$this->checkoutId]['backTo'] ?? null);
        $this->assertSame('Back to Billing', $kept[$this->checkoutId]['backLabel'] ?? null);
        $this->assertSame([], $this->api->callsTo('POST', self::renewals()));
        $this->assertSame([['use' => 'recurringCharges'], ['use' => 'recurringCharges']], array_column($this->api->callsTo('GET', '/api/v1/paymentPlugins'), 'query'), 'The modal and its press each ask recurring charges.');
    }

    public function test_a_charge_begun_on_the_billing_page_goes_back_there_once_paid(): void
    {
        $this->signInAsMember();
        $this->api->answer('POST', self::renewals(), 202, ['recurringItem' => self::noLongerIncluded(), 'charge' => S::charge('ordered', 'signedIn')]);
        $chargeId = A::id('charge');

        $this->post(self::keepPress(), ['idempotencyKey' => str_repeat('ab', 16), 'from' => 'payments', 'shownTotal' => self::shown(250), 'etag' => self::TAG])
            ->assertRedirect('/portal/store/charges/'.$chargeId.'?from=payments');
        $this->api->answer('GET', '/api/v1/charges/'.$chargeId, 200, S::charge('succeeded', 'signedIn'));

        $this->get('/portal/store/charges/'.$chargeId.'?from=payments')->assertRedirect('/portal/payments');
    }

    public function test_an_expired_holding_says_until_when_it_was_theirs(): void
    {
        $this->signInAsMember();
        $this->scriptStore([self::noLongerIncluded(['state' => 'expired', 'graceEndsOn' => S::day('-2 days')])]);

        $card = InPlace::part((string) $this->get('/portal/store')->assertOk()->getContent(), RecurringPage::PART);

        $this->assertStringContainsString('No longer included. It was yours until '.MembershipWords::day(S::day('-2 days')).'.', $card);
        $this->assertStringNotContainsString('Yours until', $card);
    }

    public function test_keep_it_from_the_billing_page_goes_back_there(): void
    {
        $this->signInAsMember();
        $this->api->answer('POST', self::renewals(), 202, ['recurringItem' => self::noLongerIncluded(['state' => 'active', 'paidThrough' => S::day('+12 days')]), 'charge' => null]);

        $this->post(self::keepPress(), ['idempotencyKey' => str_repeat('ab', 16), 'from' => 'payments', 'shownTotal' => self::shown(0), 'etag' => self::TAG])->assertRedirect('/portal/payments');
    }

    public function test_where_someone_else_pays_and_the_server_answers_no_renewal_keep_it_is_drawn_disabled_saying_who_can(): void
    {
        $this->signInAsMember();
        $this->scriptHolding(null, true, ['payer' => A::personSummary('parent', 'Paying Parent')]);

        $page = $this->get(self::keepPage());

        $words = 'Paying Parent pays for this, so only they can keep it. Ask them to keep it from their Store.';
        $page->assertOk()->assertSee('data-mh-modal-body', false)->assertSee($words)->assertDontSee('data-testid="keepForm"', false)->assertDontSee('name="shownTotal"', false);
        InPlace::assertDisabledIn((string) $page->getContent(), 'keepSubmit', $words);
    }

    public function test_where_the_member_pays_and_the_server_answers_no_renewal_keep_it_is_drawn_disabled_for_now(): void
    {
        $this->signInAsMember();
        $this->scriptHolding(null);

        $page = $this->get(self::keepPage());

        InPlace::assertDisabledIn((string) $page->getContent(), 'keepSubmit', 'You can\'t keep this now. Try again later.');
    }

    public function test_a_refusal_is_drawn_in_the_modal_in_the_servers_words_and_a_new_key_is_drawn(): void
    {
        $this->signInAsMember();
        $this->api->answer('POST', self::renewals(), 422, A::refusal('noSavedMethod', 'Add card first, then keep it.'));
        $first = str_repeat('ab', 16);

        $this->call('POST', self::keepPress(), ['idempotencyKey' => $first, 'from' => 'store', 'shownTotal' => self::shown(250), 'etag' => self::TAG], [], [], InPlace::fromModal(url('/portal/store')))
            ->assertRedirect(self::keepPage());
        $this->scriptHolding(self::renewal(250));
        $page = $this->get(self::keepPage());

        $page->assertSeeInOrder(['data-mh-modal-refusal', 'Add card first, then keep it.', 'Keep it for $2.50'], false);
        $page->assertDontSee('value="'.$first.'"', false);
    }

    public function test_after_an_answer_whose_outcome_is_not_known_the_same_key_is_sent_again(): void
    {
        $this->signInAsMember();
        $key = str_repeat('ef', 16);
        $this->api->answer('POST', self::renewals(), 503, A::refusal('unavailable', 'The member system is not answering. Try again in a minute.'));
        $this->api->answer('POST', self::renewals(), 202, ['recurringItem' => self::noLongerIncluded(), 'charge' => S::charge('ordered', 'signedIn')]);

        $this->post(self::keepPress(), ['idempotencyKey' => $key, 'from' => 'store', 'shownTotal' => self::shown(250), 'etag' => self::TAG])->assertRedirect(self::keepPage());
        $this->scriptHolding(self::renewal(250));
        $page = $this->get(self::keepPage());
        $page->assertSee('The member system is not answering.')->assertSee('name="idempotencyKey" value="'.$key.'"', false);
        $this->post(self::keepPress(), ['idempotencyKey' => $key, 'from' => 'store', 'shownTotal' => self::shown(250), 'etag' => self::TAG])->assertRedirect('/portal/store/charges/'.A::id('charge'));

        $sent = $this->api->callsTo('POST', self::renewals());
        $this->assertCount(2, $sent);
        $this->assertSame([$key, $key], array_map(static fn (array $call): string => $call['headers']['Idempotency-Key'], $sent));
    }

    public function test_a_key_that_is_not_one_of_the_forms_own_is_never_sent_and_a_fresh_one_is(): void
    {
        $this->signInAsMember();
        $this->api->answer('POST', self::renewals(), 202, ['recurringItem' => self::noLongerIncluded(), 'charge' => S::charge('ordered', 'signedIn')]);

        $this->post(self::keepPress(), ['idempotencyKey' => 'not-a-key', 'from' => 'store', 'shownTotal' => self::shown(250), 'etag' => self::TAG])->assertRedirect('/portal/store/charges/'.A::id('charge'));

        $sent = $this->api->callsTo('POST', self::renewals())[0]['headers']['Idempotency-Key'];
        $this->assertNotSame('not-a-key', $sent);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $sent);
    }

    public function test_a_recurring_item_of_someone_elses_is_answered_as_one_that_does_not_exist(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', '/api/v1/recurringItems/'.A::id('holding'), 404, A::refusal('notFound', 'There is no such recurring item.'));
        $this->api->answer('POST', self::renewals(), 404, A::refusal('notFound', 'There is no such recurring item.'));

        $this->get(self::keepPage())->assertNotFound()->assertSee('There is no such recurring item.')->assertDontSee('Keep it for');
        $this->post(self::keepPress(), ['idempotencyKey' => str_repeat('ab', 16), 'from' => 'store', 'shownTotal' => self::shown(250), 'etag' => self::TAG])->assertRedirect(self::keepPage());
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/charges/'.A::id('charge')));
    }

    public function test_the_press_and_the_modal_ask_a_sign_in(): void
    {
        $this->get(self::keepPage())->assertRedirect();
        $this->post(self::keepPress(), ['idempotencyKey' => str_repeat('ab', 16), 'etag' => self::TAG])->assertRedirect();
        $this->assertSame([], $this->api->callsTo('POST', self::renewals()));
    }
}
