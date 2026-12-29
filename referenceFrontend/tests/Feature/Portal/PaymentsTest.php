<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Payments\PayWithSavedMethod;
use App\Http\Controllers\Portal\Payments\ShowCharge;
use App\Http\Controllers\Portal\Payments\ShowPayments;
use App\Http\Middleware\RespondToModal;
use App\Services\Admin\AdminFeedback;
use App\Services\Checkout\CheckoutSessions;
use App\Services\Checkout\CheckoutWait;
use App\Services\Checkout\CheckoutWords;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Checkout\CheckoutTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CheckoutWayBack;
use Tests\Support\CreditAnswers;
use Tests\Support\IncludedPages;
use Tests\Support\InPlace;

/**
 * The member's Billing page, with the client faked: what it reads when it opens, paying an invoice with the saved card
 * and waiting for the charge, paying with a new card through the checkout, the legal name each invoice listed keeps,
 * when and how each invoice was paid, and saving, replacing and removing the saved card with the reauthentication each
 * asks (POR-6, PAY-36, PAY-16).
 */
final class PaymentsTest extends CheckoutTestCase
{
    private string $invoiceId;

    private string $methodId;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->invoiceId = A::id('invoice');
        $this->methodId = A::id('method');
    }

    /**
     * The member's path at the API.
     */
    private function person(): string
    {
        return '/api/v1/people/'.$this->personId;
    }

    /**
     * An invoice of the member's, as the ledger gives it.
     *
     * @param  int  $owed  What is still owed on it, in cents.
     * @param  string  $lineType  The type of its one line.
     * @param  ?string  $id  Its id; null for the test's own invoice.
     * @return array<string, mixed>
     */
    private function invoice(int $owed = 2500, string $lineType = 'membershipTerm', ?string $id = null): array
    {
        $money = static fn (int $amount): array => ['amount' => $amount, 'currency' => 'USD'];

        return [
            'id' => $id ?? $this->invoiceId,
            'etag' => '"re2944c4aaa9b2f14550c98605c620716"', 'reference' => 'INV-7Q2M', 'payer' => A::personSummary('signedIn', 'Sample Member'), 'reassigned' => false, 'type' => 'renewal',
            'state' => $owed > 0 ? 'open' : 'paid', 'reason' => null, 'raisedAt' => A::MOMENT, 'dueOn' => self::day('-3 days'), 'overdue' => $owed > 0,
            'lines' => [[
                'id' => A::id('line'),
                'etag' => '"rc4a9d3c37821e8ede34bc49d67c3b1eb"', 'type' => $lineType, 'forId' => A::id('membership'), 'words' => 'Monthly membership', 'amount' => $money(2500),
                'priceChanges' => [], 'taxes' => [], 'termStartsOn' => null, 'termEndsOn' => null, 'total' => $money(2500), 'adjusted' => $money(0),
                'adjustments' => [], 'paid' => $money(2500 - $owed), 'refunded' => $money(0), 'owed' => $money($owed), 'state' => $owed > 0 ? 'open' : 'paid',
            ]],
            'total' => $money(2500), 'tax' => $money(0), 'paid' => $money(2500 - $owed), 'owed' => $money($owed), 'payments' => [], 'broughtByImport' => false, 'checkoutUse' => 'singlePayments',
            'raisedByPersonId' => null,
        ];
    }

    /**
     * The member's saved card.
     *
     * @return array<string, mixed>
     */
    private function method(): array
    {
        return ['id' => $this->methodId, 'etag' => '"ra5b2c7d17d467cda89ee16d5783053f9"', 'personId' => $this->personId, 'plugin' => ['id' => $this->pluginId, 'etag' => '"rd095e994a94df5b001680c1cf0f7f863"', 'name' => 'samplePay'], 'type' => 'card', 'brand' => 'Visa', 'lastFour' => '4242',
            'expiryMonth' => 8, 'expiryYear' => 2099, 'savedAt' => A::MOMENT, 'expiresBeforeNextRenewal' => false];
    }

    /**
     * A charge to the saved card.
     *
     * @param  string  $state  Its state.
     * @param  ?string  $reason  Why it failed.
     * @return array<string, mixed>
     */
    private function charge(string $state, ?string $reason = null): array
    {
        return ['id' => A::id('charge'), 'etag' => '"r48ba311c3717b2d12c4cd4283c334a7d"', 'payer' => A::personSummary('signedIn', 'Sample Member'), 'state' => $state, 'stuck' => false, 'amount' => ['amount' => 2500, 'currency' => 'USD'],
            'description' => 'Monthly membership', 'paymentMethodId' => $this->methodId, 'orderedAt' => A::MOMENT, 'settledAt' => null,
            'paymentId' => null, 'failureReason' => $reason, 'orderedByPersonId' => null, 'purchaseId' => null];
    }

    /**
     * The idempotency key each form carries, by the address it posts to.
     *
     * @param  string  $html  The page.
     * @param  array<string, string>  $forms  Each form's address, by a name.
     * @return array<string, string>
     */
    private static function keysOf(string $html, array $forms): array
    {
        $keys = [];
        foreach ($forms as $name => $action) {
            self::assertSame(1, preg_match('#action="'.preg_quote($action, '#').'".*?name="idempotencyKey" value="([0-9a-f]{32})"#s', $html, $found), $name.' carries a key.');
            $keys[$name] = $found[1] ?? '';
        }

        return $keys;
    }

    /**
     * Script what the page reads.
     *
     * @param  bool  $withMethod  Whether a card is saved.
     * @param  ?list<array<string, mixed>>  $invoices  The invoices read; null for one owed on and one paid.
     * @param  list<array<string, mixed>>  $taxes  The next charge's taxes by name.
     */
    private function scriptPage(bool $withMethod = true, ?array $invoices = null, array $taxes = []): void
    {
        $money = static fn (int $amount): array => ['amount' => $amount, 'currency' => 'USD'];
        $this->api->respond('GET', $this->person().'/account', 200, IncludedPages::fold(['personId' => $this->personId, 'etag' => '"rd528b4dfdd572742dd755cb7f4403be3"', 'legacySubscriptions' => [], 'billingDay' => null,
            'nextCharge' => ['dueOn' => self::day('+20 days'), 'lines' => [['type' => 'membershipTerm', 'forId' => A::id('membership'), 'words' => 'Monthly membership', 'beforeTax' => $money(2500), 'priceChanges' => [], 'tax' => $money(0), 'taxes' => [], 'total' => $money(2500), 'termStartsOn' => null, 'termEndsOn' => null]], 'tax' => $money(0), 'taxes' => $taxes, 'total' => $money(2500)],
            'owed' => $money(2500), 'overdue' => $money(2500), 'inCredit' => $money(0), 'savedMethod' => null, 'things' => []], ['things', 'legacySubscriptions']));
        $invoices ??= [$this->invoice(), $this->invoice(0)];
        $this->api->respond('GET', $this->person().'/invoices', 200, A::list($invoices));
        foreach ($withMethod ? $invoices : [] as $invoice) {
            // Each invoice still owed on is read alone, for what the saved card is charged once credit comes off.
            if (($invoice['owed']['amount'] ?? 0) > 0) {
                $this->api->respond('GET', '/api/v1/invoices/'.$invoice['id'], 200, CreditAnswers::off($invoice['owed'], $invoice));
            }
        }
        $this->api->respond('GET', $this->person().'/paymentMethods', 200, A::list($withMethod ? [$this->method()] : []));
    }

    public function test_the_page_shows_what_is_owed_the_invoice_to_pay_and_the_saved_card_from_the_account_read_with_its_lists(): void
    {
        $this->signInAsMember();
        $this->scriptPage();

        $page = $this->get('/portal/payments');

        self::assertPortalPage($page);
        $this->assertStringContainsString('<span class="nav-link-title">Billing</span>', self::barOf($page), 'The member\'s menu offers the page.');
        $page->assertSee('Visa ending in 4242')->assertSee('href="'.url('/portal/payments/invoices/'.$this->invoiceId).'" data-testid="invoiceToPayLink">Invoice INV-7Q2M</a>: $25.00 owed', false)->assertSee('with your saved card')
            ->assertSee('action="'.url('/portal/payments/invoices/'.$this->invoiceId.'/saved-method-charges').'" data-testid="payWithSavedMethodForm" data-mh-page>', false)->assertDontSee('Also save the card')
            ->assertSee('action="'.url('/portal/payments/invoices/'.$this->invoiceId.'/checkouts').'" data-testid="payWithNewCardForm" data-mh-page>', false)
            ->assertSee('data-testid="replaceMethodForm" data-mh-page>', false);
        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-testid="invoiceToPay"'), 'Only the invoice still owed on is offered to pay.');
        $this->assertSame([['include' => 'paymentMethods,invoices,things']], array_column($this->api->callsTo('GET', $this->person().'/account'), 'query'), 'The account is read once, with its saved methods, its invoices and what is billed.');
        foreach (['/invoices', '/payments', '/paymentMethods', '/recurring-items'] as $read) {
            $this->assertSame([], $this->api->callsTo('GET', $this->person().$read), $read.' comes with the account or the person.');
        }
        $this->assertSame([['include' => 'recurringItems']], array_column($this->api->callsTo('GET', $this->person()), 'query'), 'The person is read once, with their recurring items.');
        $this->assertSame([['limit' => '200', 'use' => 'recurringCharges'], ['limit' => '200', 'use' => 'singlePayments']], array_column($this->api->callsTo('GET', '/api/v1/paymentPlugins'), 'query'), 'The ways to pay are read once for each use the forms draw.');
        $page->assertDontSee('data-testid="invoiceReassigned"', false);
    }

    public function test_the_next_charge_names_each_of_its_taxes_with_its_amount(): void
    {
        $this->signInAsMember();
        $this->scriptPage(taxes: [['name' => 'State', 'amount' => ['amount' => 150, 'currency' => 'USD']], ['name' => 'County', 'amount' => ['amount' => 38, 'currency' => 'USD']]]);

        $page = $this->get('/portal/payments');

        $page->assertSeeInOrder(['Next charge, on', 'Monthly membership', 'Includes', 'State $1.50', 'County $0.38', 'Total, tax included']);
        $this->assertSame(2, substr_count((string) $page->getContent(), 'data-testid="paymentsNextChargeTax"'));
        $this->assertSame(1, substr_count((string) $page->getContent(), 'Includes'), 'One label stands before the taxes.');
    }

    public function test_a_next_charge_with_no_tax_draws_no_taxes(): void
    {
        $this->signInAsMember();
        $this->scriptPage();

        $this->get('/portal/payments')->assertSee('Total, tax included')->assertDontSee('data-testid="paymentsNextChargeTaxes"', false)->assertDontSee('Includes');
    }

    public function test_the_saved_card_names_the_payment_company_that_keeps_it(): void
    {
        $this->signInAsMember();
        $this->scriptPage();

        $this->get('/portal/payments')->assertSeeInOrder(['Your saved card', 'Visa ending in 4242', 'Saved with samplePay']);
    }

    public function test_an_invoice_that_passed_to_the_member_as_the_new_payer_says_so_under_its_heading_and_nowhere_else(): void
    {
        $this->signInAsMember();
        $this->scriptPage(true, [[...$this->invoice(), 'reassigned' => true]]);

        $page = $this->get('/portal/payments');

        $page->assertOk()->assertSeeInOrder(['Invoice INV-7Q2M</a>: $25.00 owed', 'Raised for the household&#039;s former payer. You owe it since you became the payer.', 'with your saved card'], false);
        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-testid="invoiceReassigned"'), 'The line is on the invoice to pay, and not on the list of invoices.');
    }

    public function test_each_invoice_listed_says_billed_to_the_legal_name_it_keeps_where_the_answer_gives_it_and_nothing_where_it_does_not(): void
    {
        $this->signInAsMember();
        $this->scriptPage(true, [
            [...$this->invoice(0), 'reference' => 'INV-NAMED', 'raisedFor' => ['id' => $this->personId, 'etag' => '"rff66b7195ce9117c5a6e90664e41ae3c"', 'legalName' => 'Sample Legal Member']],
            [...$this->invoice(0, 'membershipTerm', A::id('older')), 'reference' => 'INV-OLDER'],
        ]);

        $page = $this->get('/portal/payments');

        $page->assertOk()->assertSeeInOrder([
            '>INV-NAMED</a><span class="d-block text-secondary" data-testid="billedTo">Billed to Sample Legal Member</span></td>', '>INV-OLDER</a></td>',
        ], false);
        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-testid="billedTo"'), 'Only the invoice whose answer carries the name says it.');
    }

    public function test_each_invoice_listed_says_when_and_how_each_of_its_payments_was_made_and_nothing_where_none_was(): void
    {
        $money = static fn (int $amount): array => ['amount' => $amount, 'currency' => 'USD'];
        $this->signInAsMember();
        $this->scriptPage(true, [
            [...$this->invoice(0), 'reference' => 'INV-PAID', 'payments' => [
                ['paymentId' => A::id('cash'), 'reference' => 'P-CASH', 'method' => 'cash', 'receivedOn' => '2030-01-14', 'amount' => $money(1000)],
                ['paymentId' => A::id('online'), 'reference' => 'P-ONLINE', 'method' => 'plugin', 'receivedOn' => '2030-01-20', 'amount' => $money(1500)],
            ]],
            [...$this->invoice(2500, 'membershipTerm', A::id('owed')), 'reference' => 'INV-OWED'],
        ]);

        $page = $this->get('/portal/payments');

        $page->assertOk()->assertSeeInOrder(['>INV-PAID</a>', '<span class="d-block" data-testid="invoicePaid">14 Jan 2030, Cash</span><span class="d-block" data-testid="invoicePaid">20 Jan 2030, Online</span>', '>INV-OWED</a>'], false);
        $this->assertSame(2, substr_count((string) $page->getContent(), 'data-testid="invoicePaid"'), 'Each payment made on an invoice is its own line, and an invoice with none says nothing.');
    }

    public function test_a_change_of_plan_scheduled_for_the_next_billing_day_is_named_with_its_day(): void
    {
        $change = ['id' => A::id('planchange'), 'etag' => '"rfb82234817b5749bf38876d550ca893f"', 'membershipId' => A::id('membershipgood'), 'fromPlan' => ['id' => A::id('plan'), 'etag' => '"r43b5100d6c4deaef7ac15c2b73a2ad69"', 'name' => 'Sample plan'],
            'toPlan' => ['id' => A::id('family'), 'etag' => '"raebd329f985a724815c02cab628ed78d"', 'name' => 'Family'], 'state' => 'scheduled', 'effectiveOn' => self::day('+21 days'), 'invoiceId' => null, 'chargeId' => null, 'refundOrderId' => null, 'createdAt' => A::MOMENT];
        $this->signInAsMember([], [['pendingPlanChange' => $change] + self::membershipResponse('good')]);
        $money = static fn (int $amount): array => ['amount' => $amount, 'currency' => 'USD'];
        $this->api->respond('GET', $this->person().'/account', 200, IncludedPages::fold(['personId' => $this->personId, 'etag' => '"rd528b4dfdd572742dd755cb7f4403be3"', 'legacySubscriptions' => [], 'billingDay' => null, 'nextCharge' => null,
            'owed' => $money(0), 'overdue' => $money(0), 'inCredit' => $money(0), 'savedMethod' => null, 'things' => []], ['things', 'legacySubscriptions']));
        $this->api->respond('GET', $this->person().'/invoices', 200, A::list([]));
        $this->api->respond('GET', $this->person().'/paymentMethods', 200, A::list([$this->method()]));

        $this->get('/portal/payments')->assertOk()
            ->assertSee('data-testid="paymentsPlanChange">Your plan changes to Family on '.CarbonImmutable::now('UTC')->modify('+21 days')->format('j M Y').', and is charged at that plan\'s price from then.</p>', false);
    }

    public function test_a_balance_with_nothing_owed_says_so_and_draws_only_the_credit_it_holds(): void
    {
        $this->signInAsMember();
        $money = static fn (int $amount): array => ['amount' => $amount, 'currency' => 'USD'];
        $this->api->respond('GET', $this->person().'/account', 200, IncludedPages::fold(['personId' => $this->personId, 'etag' => '"rd528b4dfdd572742dd755cb7f4403be3"', 'legacySubscriptions' => [], 'billingDay' => null, 'nextCharge' => null,
            'owed' => $money(0), 'overdue' => $money(0), 'inCredit' => $money(50000), 'savedMethod' => null, 'things' => []], ['things', 'legacySubscriptions']));
        $this->api->respond('GET', $this->person().'/invoices', 200, A::list([]));
        $this->api->respond('GET', $this->person().'/paymentMethods', 200, A::list([$this->method()]));

        $this->get('/portal/payments')->assertOk()
            ->assertSee('data-testid="paymentsInCredit">$500.00</dd>', false)
            ->assertSee('data-testid="paymentsNothingDue">No balance due.</p>', false)
            ->assertSee('data-testid="paymentsNoNextCharge">No upcoming charges.</p>', false)
            ->assertDontSee('data-testid="paymentsOwedAmount"', false)
            ->assertDontSee('data-testid="paymentsOverdue"', false);
    }

    public function test_a_canceled_membership_is_said_to_be_charged_no_more_with_the_day_it_ends(): void
    {
        $this->signInAsMember([], [['endsOn' => self::day('+20 days'), 'canceledAt' => A::MOMENT] + self::membershipResponse('good')]);
        $money = static fn (int $amount): array => ['amount' => $amount, 'currency' => 'USD'];
        $this->api->respond('GET', $this->person().'/account', 200, IncludedPages::fold(['personId' => $this->personId, 'etag' => '"rd528b4dfdd572742dd755cb7f4403be3"', 'legacySubscriptions' => [], 'billingDay' => null, 'nextCharge' => null,
            'owed' => $money(0), 'overdue' => $money(0), 'inCredit' => $money(0), 'savedMethod' => null, 'things' => []], ['things', 'legacySubscriptions']));
        $this->api->respond('GET', $this->person().'/invoices', 200, A::list([]));
        $this->api->respond('GET', $this->person().'/paymentMethods', 200, A::list([$this->method()]));

        $this->get('/portal/payments')->assertOk()
            ->assertSee('data-testid="paymentsCanceled">No further charges. Your membership ends on '.CarbonImmutable::now('UTC')->modify('+20 days')->format('j M Y').'.</p>', false)
            ->assertDontSee('data-testid="paymentsNoNextCharge"', false);
    }

    public function test_with_no_saved_card_the_page_offers_to_save_one_and_to_save_the_card_paid_with(): void
    {
        $this->signInAsMember();
        $this->scriptPage(false);

        $this->get('/portal/payments')->assertOk()->assertSee('Add card')->assertSee('Also save the card for renewals')->assertDontSee('with your saved card');
    }

    public function test_save_a_card_and_every_form_that_pays_are_pages_of_their_own_and_never_act_in_place(): void
    {
        $forms = [];
        foreach ([false, true] as $withMethod) {
            $this->drawAfresh();
            $this->signInAsMember();
            $this->scriptPage($withMethod);
            $html = (string) $this->get('/portal/payments', InPlace::read(ShowPayments::METHOD))->assertOk()->getContent();
            preg_match_all('#<form\b[^>]*>#', InPlace::part($html, 'toPay'), $found);
            $forms = [...$forms, ...$found[0]];
            if (! $withMethod) {
                $this->assertSame(1, preg_match('#<form\b[^>]*data-testid="saveMethodForm"[^>]*>#', $html, $save));
                $forms[] = $save[0] ?? '';
            }
        }

        $this->assertCount(4, $forms, 'Pay with a new card with no card saved, Add card, and both ways to pay with one saved.');
        foreach ($forms as $form) {
            $this->assertStringContainsString('data-mh-page', $form);
            $this->assertStringNotContainsString('data-mh-target', $form, 'A form that pays never names a part.');
        }
    }

    public function test_saving_the_card_starts_ticked_only_where_the_invoice_pays_for_a_membership_term(): void
    {
        $this->signInAsMember();
        $fee = A::id('feeinvoice');
        $this->scriptPage(false, [$this->invoice(), $this->invoice(1000, 'fee', $fee)]);

        $content = (string) $this->get('/portal/payments')->assertOk()->getContent();

        $this->assertStringContainsString('id="saveMethod'.$this->invoiceId.'" name="saveMethod" value="1" checked', $content, 'A membership\'s term saves the card unless the person unticks it.');
        $this->assertMatchesRegularExpression('/id="saveMethod'.$fee.'" name="saveMethod" value="1"\s*>/', $content, 'Any other invoice leaves it unticked.');
    }

    public function test_each_form_that_pays_carries_a_key_of_its_own_and_an_unsure_refusal_gives_its_key_back_to_that_form_alone(): void
    {
        $other = A::id('otherinvoice');
        $forms = [
            'saved' => url('/portal/payments/invoices/'.$this->invoiceId.'/saved-method-charges'),
            'new' => url('/portal/payments/invoices/'.$this->invoiceId.'/checkouts'),
            'otherSaved' => url('/portal/payments/invoices/'.$other.'/saved-method-charges'),
            'otherNew' => url('/portal/payments/invoices/'.$other.'/checkouts'),
        ];
        $this->signInAsMember();
        $this->scriptPage(true, [$this->invoice(), $this->invoice(1000, 'fee', $other)]);
        $first = self::keysOf((string) $this->get('/portal/payments')->assertOk()->getContent(), $forms);
        $this->assertCount(4, array_unique($first), 'Four forms, four keys.');

        $this->api->respond('POST', '/api/v1/invoices/'.$this->invoiceId.'/pay', 503, A::refusal('unavailable', 'The system cannot answer just now. Try again in a minute.'));
        $this->post('/portal/payments/invoices/'.$this->invoiceId.'/saved-method-charges', ['etag' => '"rTestTag"', 'idempotencyKey' => $first['saved'], PayWithSavedMethod::SHOWN => '1800 USD'])->assertRedirect('/portal/payments');
        $this->drawAfresh();
        $this->signInAsMember();
        $this->scriptPage(true, [$this->invoice(), $this->invoice(1000, 'fee', $other)]);
        $again = self::keysOf((string) $this->get('/portal/payments')->assertOk()->getContent(), $forms);

        $this->assertSame($first['saved'], $again['saved'], 'The form refused gets its key back.');
        $this->assertNotContains($first['saved'], [$again['new'], $again['otherSaved'], $again['otherNew']], 'No other form carries it.');
    }

    public function test_paying_with_the_saved_card_orders_the_charge_once_and_shows_what_came_of_it(): void
    {
        $this->signInAsMember();
        $key = str_repeat('cd', 16);
        $this->api->respond('POST', '/api/v1/invoices/'.$this->invoiceId.'/pay', 202, ['charge' => $this->charge('ordered'), 'creditApplied' => ['amount' => 0, 'currency' => 'USD'], 'invoice' => $this->invoice()]);
        $chargeId = A::id('charge');

        $this->post('/portal/payments/invoices/'.$this->invoiceId.'/saved-method-charges', ['etag' => '"rTestTag"', 'idempotencyKey' => $key, PayWithSavedMethod::SHOWN => '1800 USD'])
            ->assertStatus(303)->assertRedirect('/portal/payments/charges/'.$chargeId);
        $this->assertSame($key, $this->api->callsTo('POST', '/api/v1/invoices/'.$this->invoiceId.'/pay')[0]['headers']['Idempotency-Key']);

        $this->api->respond('GET', '/api/v1/charges/'.$chargeId, 200, $this->charge('pending'));
        $this->api->respond('GET', '/api/v1/charges/'.$chargeId, 200, $this->charge('failed', 'payerMustAct'));
        $page = $this->get('/portal/payments/charges/'.$chargeId);

        self::assertPortalPage($page);
        $page->assertSee('Your bank declined the card')->assertDontSee('payerMustAct');
        $this->assertCount(2, $this->api->callsTo('GET', '/api/v1/charges/'.$chargeId));
    }

    public function test_credit_that_comes_off_an_invoice_is_drawn_and_the_press_is_held_to_what_the_card_is_charged(): void
    {
        $this->signInAsMember();
        // The invoice's own read, scripted first, is the one the page reads.
        $this->api->respond('GET', '/api/v1/invoices/'.$this->invoiceId, 200, ['etag' => '"r5489e20d03717386f196a689974f81a2"', ...$this->invoice(), 'creditApplied' => ['amount' => 1000, 'currency' => 'USD'], 'amountDue' => ['amount' => 1500, 'currency' => 'USD']]);
        $this->scriptPage(invoices: [$this->invoice()]);

        $page = (string) $this->get('/portal/payments')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#data-testid="invoiceToPayCredit".*?−\$10\.00.*?data-testid="invoiceToPayDue".*?\$15\.00.*?Pay \$15\.00 with your saved card#s', $page);
        $this->assertStringContainsString('name="'.PayWithSavedMethod::SHOWN.'" value="1500 USD"', $page);
        $tag = $this->invoice()['etag'];
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e($tag).'">', $page, 'The form carries the tag of the invoice as its read gave it.');
        $this->api->respond('POST', '/api/v1/invoices/'.$this->invoiceId.'/pay', 202, ['charge' => $this->charge('ordered'), 'creditApplied' => ['amount' => 1000, 'currency' => 'USD'], 'invoice' => $this->invoice()]);
        $this->post('/portal/payments/invoices/'.$this->invoiceId.'/saved-method-charges', ['etag' => $tag, 'idempotencyKey' => str_repeat('cd', 16), PayWithSavedMethod::SHOWN => '1500 USD'])->assertStatus(303);
        $this->assertSame(['expectedTotal' => ['amount' => 1500, 'currency' => 'USD']], $this->api->callsTo('POST', '/api/v1/invoices/'.$this->invoiceId.'/pay')[0]['body']);
        $this->assertSame($tag, $this->api->callsTo('POST', '/api/v1/invoices/'.$this->invoiceId.'/pay')[0]['headers']['If-Match'] ?? null);
    }

    public function test_an_invoice_the_credit_pays_in_full_is_paid_with_the_credit_and_says_so(): void
    {
        $this->signInAsMember();
        // The invoice's own read, scripted first, is the one the page reads.
        $this->api->respond('GET', '/api/v1/invoices/'.$this->invoiceId, 200, ['etag' => '"r5489e20d03717386f196a689974f81a2"', ...$this->invoice(), 'creditApplied' => ['amount' => 2500, 'currency' => 'USD'], 'amountDue' => ['amount' => 0, 'currency' => 'USD']]);
        $this->scriptPage(invoices: [$this->invoice()]);

        $this->get('/portal/payments')->assertOk()->assertSee('Pay with your credit')->assertDontSee('Pay $0.00');
        $this->api->respond('POST', '/api/v1/invoices/'.$this->invoiceId.'/pay', 202, ['charge' => null, 'creditApplied' => ['amount' => 2500, 'currency' => 'USD'], 'invoice' => $this->invoice()]);

        $this->post('/portal/payments/invoices/'.$this->invoiceId.'/saved-method-charges', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('cd', 16), PayWithSavedMethod::SHOWN => '0 USD'])
            ->assertStatus(303)->assertRedirect('/portal/payments')->assertSessionHas(AdminFeedback::DONE, PayWithSavedMethod::PAID_WITH_CREDIT);
    }

    public function test_a_charge_still_not_settled_says_so_and_checks_again_by_itself(): void
    {
        $this->signInAsMember();
        $chargeId = A::id('charge');
        $this->api->respond('GET', '/api/v1/charges/'.$chargeId, 200, $this->charge('sending'));

        $this->get('/portal/payments/charges/'.$chargeId)->assertOk()->assertSee('id="charge" data-mh-part', false)->assertSee('data-mh-read-again="'.ShowCharge::CHECK_AGAIN_SECONDS.'"', false)->assertSee('data-mh-read-again-for="'.$chargeId.'"', false)
            ->assertSee('Your payment is being processed. This page updates by itself in a moment. Do not pay again.')->assertDontSee('payment company');
        $this->assertCount(CheckoutWait::READS, $this->api->callsTo('GET', '/api/v1/charges/'.$chargeId));
    }

    public function test_an_invoice_of_someone_elses_is_answered_as_one_that_does_not_exist(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', '/api/v1/invoices/'.$this->invoiceId.'/pay', 404, A::refusal('notFound', 'There is no such invoice.'));

        $this->from('/portal/payments')->post('/portal/payments/invoices/'.$this->invoiceId.'/saved-method-charges', ['etag' => '"rTestTag"', PayWithSavedMethod::SHOWN => '1800 USD'])->assertRedirect('/portal/payments');
        $this->scriptPage();

        $this->get('/portal/payments')->assertSee('There is no such invoice.');
    }

    public function test_paying_with_a_new_card_starts_the_checkout_and_keeps_it_for_the_checkout_page(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
        $this->api->respond('POST', '/api/v1/checkouts', 201, $this->started(true));

        $this->post('/portal/payments/invoices/'.$this->invoiceId.'/checkouts', ['saveMethod' => '1'])->assertStatus(303)->assertRedirect('/checkout/'.$this->checkoutId);

        $this->assertSame(['invoiceIds' => [$this->invoiceId], 'pluginId' => $this->pluginId, 'saveMethod' => true], CheckoutWayBack::without($this->api->callsTo('POST', '/api/v1/checkouts')[0]['body']));
        $kept = session(CheckoutSessions::SESSION);
        $this->assertIsArray($kept);
        $this->assertSame(self::SECRET, $kept[$this->checkoutId]['secret'] ?? null);
        $this->assertSame('/portal/payments', $kept[$this->checkoutId]['backTo'] ?? null);
    }

    public function test_the_checkout_page_paying_with_a_new_card_leads_to_allows_the_hosts_its_plugin_names(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
        $this->api->respond('POST', '/api/v1/checkouts', 201, $this->started(true, 2500, self::fieldsWithHosts()));

        $this->post('/portal/payments/invoices/'.$this->invoiceId.'/checkouts', ['saveMethod' => '1'])->assertRedirect('/checkout/'.$this->checkoutId);

        $this->assertTheCheckoutPageAllowsItsPluginsHosts($this->checkout('open', null, self::fieldsWithHosts(), true));
    }

    public function test_a_plugin_at_the_companys_own_page_is_given_the_two_fixed_addresses_and_a_state(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/invoices/'.$this->invoiceId, 200, $this->invoice());
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->plugins('redirect'));
        $this->api->respond('POST', '/api/v1/checkouts', 201, $this->started());

        $this->post('/portal/payments/invoices/'.$this->invoiceId.'/checkouts')->assertRedirect('/checkout/'.$this->checkoutId);

        $body = $this->api->callsTo('POST', '/api/v1/checkouts')[0]['body'];
        $this->assertIsArray($body);
        $this->assertArrayNotHasKey('saveMethod', $body);
        $this->assertIsArray($body['redirect']);
        $this->assertStringEndsWith('/checkout/return', $body['redirect']['returnUrl']);
        $this->assertStringEndsWith('/checkout/cancel', $body['redirect']['cancelUrl']);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{16,200}$/', $body['redirect']['state']);
        $kept = session(CheckoutSessions::SESSION);
        $this->assertIsArray($kept);
        $this->assertSame($body['redirect']['state'], $kept[$this->checkoutId]['returnState'] ?? null);
    }

    public function test_the_same_press_twice_for_a_plugin_at_the_companys_own_page_sends_one_body(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/invoices/'.$this->invoiceId, 200, $this->invoice());
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->plugins('redirect'));
        $this->api->respond('POST', '/api/v1/checkouts', 201, $this->started());
        $key = str_repeat('ab', 16);

        $this->post('/portal/payments/invoices/'.$this->invoiceId.'/checkouts', ['idempotencyKey' => $key])->assertRedirect('/checkout/'.$this->checkoutId);
        $this->post('/portal/payments/invoices/'.$this->invoiceId.'/checkouts', ['idempotencyKey' => $key])->assertRedirect('/checkout/'.$this->checkoutId);
        $this->post('/portal/payments/invoices/'.$this->invoiceId.'/checkouts', ['idempotencyKey' => str_repeat('cd', 16)])->assertRedirect('/checkout/'.$this->checkoutId);

        $calls = $this->api->callsTo('POST', '/api/v1/checkouts');
        $this->assertCount(3, $calls);
        $this->assertSame($calls[0]['body'], $calls[1]['body'], 'A repeat under one key sends the same state, so the server\'s first answer still fits it.');
        $this->assertIsArray($calls[0]['body']);
        $this->assertIsArray($calls[2]['body']);
        $this->assertNotSame($calls[0]['body']['redirect']['state'], $calls[2]['body']['redirect']['state'], 'Another press has another state.');
        $this->assertStringNotContainsString($key, (string) json_encode($calls[0]['body']), 'The key is not the state.');
    }

    public function test_with_no_plugin_on_offer_the_page_says_so_and_starts_nothing(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/invoices/'.$this->invoiceId, 200, $this->invoice());
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, ['items' => [], 'nextCursor' => null, 'previousCursor' => null]);

        $this->from('/portal/payments')->post('/portal/payments/invoices/'.$this->invoiceId.'/checkouts')->assertRedirect('/portal/payments');
        $this->scriptPage();

        $this->get('/portal/payments')->assertSee('No way to pay is set up here yet');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/checkouts'));
    }

    public function test_saving_a_card_starts_a_checkout_that_saves_with_no_reauthentication(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
        $this->api->respond('POST', $this->person().'/paymentMethods/save', 201, $this->started(true, 0));

        $this->post('/portal/payments/method-saves')->assertRedirect('/checkout/'.$this->checkoutId);

        $this->assertSame(['pluginId' => $this->pluginId], CheckoutWayBack::without($this->api->callsTo('POST', $this->person().'/paymentMethods/save')[0]['body']));
    }

    public function test_the_checkout_page_saving_a_card_leads_to_allows_the_hosts_its_plugin_names(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
        $this->api->respond('POST', $this->person().'/paymentMethods/save', 201, $this->started(true, 0, self::fieldsWithHosts()));

        $this->post('/portal/payments/method-saves')->assertRedirect('/checkout/'.$this->checkoutId);

        $this->assertTheCheckoutPageAllowsItsPluginsHosts($this->checkout('open', null, self::fieldsWithHosts(), true, 0));
    }

    public function test_replacing_the_card_asks_the_reauthentication_first_and_keeps_the_saved_card_until_then(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
        $this->api->respond('POST', $this->person().'/paymentMethods/replace', 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 201, A::begunReauthentication());

        $this->from('/portal/payments')->post('/portal/payments/method-replacements', ['idempotencyKey' => str_repeat('ef', 16)])->assertRedirect('/portal/payments');

        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/frontendReauthentications'), 'The reauthentication is begun.');
        $this->assertNull(session(CheckoutSessions::SESSION), 'No checkout is kept until the reauthentication is given.');
        $this->assertSame([['limit' => '200', 'use' => 'recurringCharges']], array_column($this->api->callsTo('GET', '/api/v1/paymentPlugins'), 'query'), 'Replace the card asks recurring charges.');
        $this->assertSame([], $this->api->callsTo('DELETE', $this->person().'/paymentMethods/'.$this->methodId));
    }

    public function test_removing_the_card_says_renewals_are_no_longer_charged_to_it(): void
    {
        $this->signInAsMember();
        $this->api->respond('DELETE', $this->person().'/paymentMethods/'.$this->methodId, 204, null);

        $this->delete('/portal/payments/methods/'.$this->methodId)->assertRedirect('/portal/payments');
        $this->scriptPage(false);

        $this->get('/portal/payments')->assertDontSee('data-testid="done"', false);
        $this->assertCount(1, $this->api->callsTo('DELETE', $this->person().'/paymentMethods/'.$this->methodId));
    }

    public function test_remove_the_card_acts_in_place_redrawing_the_saved_card_and_the_ways_to_pay(): void
    {
        $this->signInAsMember();
        $this->api->respond('DELETE', $this->person().'/paymentMethods/'.$this->methodId, 204, null);

        $this->call('DELETE', '/portal/payments/methods/'.$this->methodId, ['etag' => '"rTestTag"'], [], [], InPlace::pressed(ShowPayments::METHOD, url('/portal/payments')))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, '/portal/payments');
        $this->scriptPage(false);
        $html = (string) $this->get('/portal/payments', InPlace::read(ShowPayments::METHOD))->assertOk()->getContent();

        $parts = InPlace::parts($html, ShowPayments::METHOD);
        $this->assertStringContainsString('data-testid="saveMethodForm"', $parts['savedCard']);
        $this->assertStringContainsString('Also save the card for renewals', $parts['toPay']);
        $this->assertStringNotContainsString('payWithSavedMethodForm', $parts['toPay']);
        $this->assertStringNotContainsString('data-testid="done"', $html);
    }

    public function test_the_page_asks_a_sign_in(): void
    {
        $this->get('/portal/payments')->assertRedirect();
        $this->assertSame([], $this->api->callsTo('GET', $this->person().'/account'));
    }

    /**
     * The page from a marker to the first end after it, to look inside one form or card.
     *
     * @param  string  $page  The page.
     * @param  string  $from  Where the part begins.
     * @param  string  $to  Where it ends.
     */
    private static function between(string $page, string $from, string $to): string
    {
        $start = strpos($page, $from);
        self::assertNotFalse($start, $from.' is drawn.');
        $end = strpos($page, $to, $start);

        return substr($page, $start, $end === false ? null : $end - $start);
    }

    /**
     * The two uses an invoice's own checkout can be for.
     *
     * @return array<string, array{0: string}>
     */
    public static function invoiceUses(): array
    {
        return ['a single payment' => ['singlePayments'], 'a recurring charge' => ['recurringCharges']];
    }

    #[DataProvider('invoiceUses')]
    public function test_pay_with_a_new_card_draws_and_starts_at_the_plugins_offered_for_the_invoices_checkout_use(string $use): void
    {
        $this->signInAsMember();
        $this->scriptPage(true, [['checkoutUse' => $use] + $this->invoice()]);

        $this->get('/portal/payments')->assertOk()->assertDontSee('Pay with</legend>', false);
        $asked = array_column($this->api->callsTo('GET', '/api/v1/paymentPlugins'), 'query');
        $this->assertSame(array_values(array_unique([['limit' => '200', 'use' => 'recurringCharges'], ['limit' => '200', 'use' => $use]], SORT_REGULAR)), $asked, 'Replace the card asks recurring charges, and the invoice its own use, each once.');

        $this->api->respond('GET', '/api/v1/invoices/'.$this->invoiceId, 200, ['checkoutUse' => $use] + $this->invoice());
        $this->api->respond('POST', '/api/v1/checkouts', 201, $this->started());
        $this->post('/portal/payments/invoices/'.$this->invoiceId.'/checkouts')->assertRedirect('/checkout/'.$this->checkoutId);

        $this->assertSame(['limit' => '200', 'use' => $use], array_column($this->api->callsTo('GET', '/api/v1/paymentPlugins'), 'query')[count($asked)], 'The press asks the use of the invoice as read again.');
    }

    public function test_pay_with_a_new_card_that_saves_the_card_and_save_a_card_ask_the_plugins_offered_for_recurring_charges(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', '/api/v1/checkouts', 201, $this->started(true));
        $this->api->respond('POST', $this->person().'/paymentMethods/save', 201, $this->started(true, 0));

        $this->post('/portal/payments/invoices/'.$this->invoiceId.'/checkouts', ['saveMethod' => '1'])->assertRedirect('/checkout/'.$this->checkoutId);
        $this->post('/portal/payments/method-saves')->assertRedirect('/checkout/'.$this->checkoutId);

        $this->assertSame([['limit' => '200', 'use' => 'recurringCharges'], ['limit' => '200', 'use' => 'recurringCharges']], array_column($this->api->callsTo('GET', '/api/v1/paymentPlugins'), 'query'));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/invoices/'.$this->invoiceId), 'A checkout that saves the card asks recurring charges whatever the invoice says.');
    }

    public function test_two_plugins_offered_draw_pay_with_in_their_order_the_first_chosen_and_the_press_sends_the_one_chosen(): void
    {
        $this->signInAsMember();
        $this->scriptPage();
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->twoPlugins());

        $form = self::between((string) $this->get('/portal/payments')->getContent(), 'data-testid="payWithNewCardForm"', '</form>');
        $this->assertStringContainsString('<legend class="form-label">Pay with</legend>', $form);
        $first = strpos($form, 'value="'.$this->pluginId.'" checked');
        $second = strpos($form, 'value="'.A::id('secondPlugin').'"');
        $this->assertNotFalse($first, 'The first offered is chosen.');
        $this->assertNotFalse($second);
        $this->assertLessThan($second, $first, 'The plugins are drawn in the order the server gives.');
        $this->assertStringContainsString('Second payments', $form);

        $this->api->respond('GET', '/api/v1/invoices/'.$this->invoiceId, 200, $this->invoice());
        $this->api->respond('POST', '/api/v1/checkouts', 201, $this->started());
        $this->post('/portal/payments/invoices/'.$this->invoiceId.'/checkouts', ['pluginId' => ['pay' => A::id('secondPlugin')]])->assertRedirect('/checkout/'.$this->checkoutId);

        $this->assertSame(A::id('secondPlugin'), $this->api->callsTo('POST', '/api/v1/checkouts')[0]['body']['pluginId'] ?? null);
    }

    public function test_ticking_save_the_card_shows_the_ways_to_pay_offered_for_saving_in_place_and_the_press_sends_that_choice(): void
    {
        $this->signInAsMember();
        $this->scriptPage(false);
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->twoPlugins());

        $page = (string) $this->get('/portal/payments')->getContent();
        $form = self::between($page, 'data-testid="payWithNewCardForm"', '</form>');
        $this->assertStringContainsString('data-mh-shown-when="saveMethod:"', $form, 'The ways to pay the invoice are shown while the box is not ticked.');
        $this->assertStringContainsString('data-mh-shown-when="saveMethod:1"', $form, 'The ways to pay that save are shown while it is.');
        $this->assertStringContainsString('/assets/formFits.js', $page, 'The page loads the script that shows each by the box.');

        $this->api->respond('POST', '/api/v1/checkouts', 201, $this->started(true));
        $this->post('/portal/payments/invoices/'.$this->invoiceId.'/checkouts', ['saveMethod' => '1', 'pluginId' => ['pay' => $this->pluginId, 'save' => A::id('secondPlugin')]])->assertRedirect('/checkout/'.$this->checkoutId);

        $this->assertSame(A::id('secondPlugin'), $this->api->callsTo('POST', '/api/v1/checkouts')[0]['body']['pluginId'] ?? null, 'The press sends the choice of the set the box ticked shows.');
    }

    public function test_a_way_to_pay_no_longer_offered_sends_nothing_and_a_refusal_of_the_start_is_drawn_beside_the_forms_that_pay(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/invoices/'.$this->invoiceId, 200, $this->invoice());
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->twoPlugins());

        $this->from('/portal/payments')->post('/portal/payments/invoices/'.$this->invoiceId.'/checkouts', ['pluginId' => ['pay' => A::id('gonePlugin')]])->assertRedirect('/portal/payments');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/checkouts'), 'No plugin the person did not choose is sent.');
        $this->scriptPage();
        $this->assertStringContainsString(CheckoutWords::NOT_OFFERED, self::between((string) $this->get('/portal/payments')->getContent(), 'data-testid="paymentsToPay"', 'data-testid="paymentsInvoices"'));

        $this->api->respond('POST', '/api/v1/checkouts', 422, A::refusal('pluginNotOffered', 'Second payments is not offered for this payment now.'));
        $this->from('/portal/payments')->post('/portal/payments/invoices/'.$this->invoiceId.'/checkouts', ['pluginId' => ['pay' => A::id('secondPlugin')]])->assertRedirect('/portal/payments');
        $this->assertStringContainsString('Second payments is not offered for this payment now.', self::between((string) $this->get('/portal/payments')->getContent(), 'data-testid="paymentsToPay"', 'data-testid="paymentsInvoices"'));
    }

    public function test_a_refused_pay_with_a_new_card_comes_back_with_its_box_and_its_way_to_pay_as_the_member_left_them(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/invoices/'.$this->invoiceId, 200, $this->invoice());
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->twoPlugins());
        $this->api->respond('POST', '/api/v1/checkouts', 422, A::refusal('pluginNotOffered', 'Second payments is not offered for this payment now.'));

        $this->from('/portal/payments')->post('/portal/payments/invoices/'.$this->invoiceId.'/checkouts', ['pluginId' => ['pay' => A::id('secondPlugin'), 'save' => $this->pluginId]])->assertRedirect('/portal/payments');
        $this->scriptPage(false);
        $form = self::between((string) $this->get('/portal/payments')->getContent(), 'data-testid="payWithNewCardForm"', '</form>');

        $this->assertMatchesRegularExpression('/id="saveMethod'.$this->invoiceId.'" name="saveMethod" value="1"\s*>/', $form, 'The box the member left unticked is drawn unticked, though the invoice pays a term.');
        $this->assertStringContainsString('name="pluginId[pay]" value="'.A::id('secondPlugin').'" checked', $form, 'The way to pay chosen is kept.');
    }
}
