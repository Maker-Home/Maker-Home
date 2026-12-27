<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Contracts\People\GuardianshipRepository;
use App\Contracts\ReauthenticationVerifier;
use App\Contracts\SignIn\ReauthenticationRepository;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\LedgerExternalMethod;
use App\Enums\SignIn\SignInFactor;
use App\Models\Ledger\CreditPayout;
use App\Models\Ledger\CreditPayoutOrder;
use App\Models\Ledger\Payment;
use App\Models\SignIn\Reauthentication;
use App\Models\SignIn\SignInSession;
use App\Services\Ledger\LedgerNotices;
use App\Services\Ledger\LedgerReader;
use App\Services\SignInPages\ReauthenticationWords;
use App\Support\ActedBy;
use App\Support\Ledger\NewRefund;
use App\Support\Ledger\RefundPart;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * The operations on payments, balances and payouts of credit: recordExternalPayment, readPayment and
 * listPersonPayments, listPayments, the balance on the person's record, and a payout ordered then confirmed with a
 * reauthentication that names it (PAY-5, PAY-10, PAY-12, PAY-13, PAY-41, SEC-59, PRM-15).
 */
final class PaymentOperationsTest extends LedgerTestCase
{
    public function test_an_admin_records_a_check_against_an_invoice_once_and_what_is_paid_beyond_it_is_credit(): void
    {
        [$admin, $as] = $this->signedIn([Permission::MoneyPaymentCreate, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MoneyAccountView, Permission::MembersPersonView]);
        $invoice = $this->ledgerRows->invoice(amounts: [1000, 500]);
        $headers = [...$as, 'Idempotency-Key' => 'check-'.self::idempotencyKey()];
        $body = ['method' => 'check', 'amount' => ['amount' => 1600, 'currency' => self::CURRENCY], 'receivedOn' => $this->ledgerRows->day(-1), 'note' => 'Check 1042.'];

        $response = $this->callOperationFromRead('POST', '/api/v1/invoices/'.$invoice->public_id.'/payments', $body, $headers)->assertStatus(201);
        $this->callOperationFromRead('POST', '/api/v1/invoices/'.$invoice->public_id.'/payments', $body, $headers)->assertStatus(201)->assertJsonPath('id', $response->json('id'));

        $response->assertJsonPath('method', 'check')->assertJsonPath('amount.amount', 1600)->assertJsonPath('receivedOn', $this->ledgerRows->day(-1))
            ->assertJsonPath('leftAsCredit.amount', 100)->assertJsonPath('awaitingDecision', false)->assertJsonPath('note', 'Check 1042.');
        $this->callOperation('GET', '/api/v1/payments/'.$response->json('id').'?include=paidLines', headers: $as)->assertStatus(200)
            ->assertJsonPath('included.paidLines.items.0.amount.amount', 1000)->assertJsonPath('included.paidLines.items.1.amount.amount', 500)
            ->assertJsonPath('included.paidLines.items.0.invoiceReference', substr($invoice->public_id, 0, 8));
        $payment = $this->stored(Payment::class)->where('public_id', $response->json('id'))->sole();
        $this->assertSame($admin->id, $payment->recorded_by_person_id);
        $this->assertSame(1, $this->stored(Payment::class)->where('payer_person_id', $invoice->payer_person_id)->count(), 'A repeat records no second payment.');
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($invoice)->owed());
        $this->assertSame(1, $this->hooksAbout('payment.succeeded', 'paymentId', $payment->public_id));
        $this->assertSame([LedgerNotices::PAYMENT_RECEIVED], $this->noticesQueued($payment->public_id));

        $this->callOperationFromRead('POST', '/api/v1/invoices/'.$invoice->public_id.'/payments', $body, $as)->assertStatus(409)->assertJsonPath('error.code', 'nothingOwed');
        $owing = $this->ledgerRows->invoice(amounts: [300]);
        $this->callOperationFromRead('POST', '/api/v1/invoices/'.$owing->public_id.'/payments', [...$body, 'receivedOn' => $this->ledgerRows->day(1)], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['receivedOn']]]);
        $this->callOperationFromRead('POST', '/api/v1/invoices/'.$owing->public_id.'/payments', [...$body, 'method' => 'plugin'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['method']]]);
        $this->callOperationFromRead('POST', '/api/v1/invoices/'.$owing->public_id.'/payments', [...$body, 'amount' => ['amount' => 300, 'currency' => 'EUR']], $as)->assertStatus(422)->assertJsonPath('error.code', 'currencyRefused');
        $this->assertSame(0, $this->stored(Payment::class)->where('payer_person_id', $owing->payer_person_id)->count());
    }

    public function test_a_payer_reads_their_payment_with_its_receipt_and_refunds_and_another_persons_is_refused(): void
    {
        $payer = $this->people->person();
        $invoice = $this->ledgerRows->invoice($payer, [2000]);
        $payment = $this->ledgerRows->pay($invoice);
        $line = $this->app->make(LedgerReader::class)->linesOf($invoice)[0];
        $this->ledger()->refund(new NewRefund($payment, 'refund.'.$this->unknownId()->value, 'A class canceled.', [new RefundPart($line, 750)]));
        [, $own] = $this->signedInWithPersonalToken(person: $payer);
        [, $other] = $this->signedIn();

        $this->callOperation('GET', '/api/v1/payments/'.$payment->public_id.'?include=refunds,paidLines', headers: $own)->assertStatus(200)
            ->assertJsonPath('reference', substr($payment->public_id, 0, 8))->assertJsonPath('refunded.amount', 750)
            ->assertJsonPath('included.refunds.items.0.reason', 'A class canceled.')->assertJsonPath('included.paidLines.items.0.words', 'Sample line 1');
        $this->callOperation('GET', '/api/v1/payments/'.$payment->public_id, headers: $other)->assertStatus(403);
        $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/payments', headers: $own)->assertStatus(200)->assertJsonPath('items.0.id', $payment->public_id);
        $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/payments', headers: $other)->assertStatus(403);
        $this->callOperation('GET', '/api/v1/people/'.$payer->public_id, headers: $own)->assertStatus(200)->assertJsonPath('balance.owed.amount', 0)->assertJsonPath('balance.inCredit.amount', 0);
        $this->callOperation('GET', '/api/v1/people/'.$payer->public_id, headers: $other)->assertStatus(403);
    }

    public function test_the_lines_a_payment_paid_and_its_refunds_are_listed_in_order_a_page_at_a_time_and_refused_to_another_person(): void
    {
        $payer = $this->people->person();
        $invoice = $this->ledgerRows->invoice($payer, [2000, 500]);
        $payment = $this->ledgerRows->pay($invoice);
        [$first, $second] = $this->app->make(LedgerReader::class)->linesOf($invoice);
        foreach ([[$first, 750, 'A class canceled.'], [$second, 100, 'A fee waived.']] as [$line, $amount, $reason]) {
            $this->ledger()->refund(new NewRefund($payment, 'refund.'.$this->unknownId()->value, $reason, [new RefundPart($line, $amount)]));
        }
        [, $own] = $this->signedInWithPersonalToken(person: $payer);
        [, $other] = $this->signedIn();
        $path = '/api/v1/payments/'.$payment->public_id;

        $page = $this->callOperation('GET', $path.'/paidLines?limit=1', headers: $own)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $this->assertSame([$first->public_id], array_column((array) $page->json('items'), 'lineId'));
        $after = $this->callOperation('GET', $path.'/paidLines?limit=1&cursor='.urlencode((string) $page->json('nextCursor')), headers: $own)->assertStatus(200);
        $this->assertSame([$second->public_id], array_column((array) $after->json('items'), 'lineId'), 'In the order it paid them.');
        $this->assertNull($after->json('nextCursor'));
        $refunds = $this->callOperation('GET', $path.'/refunds?limit=1', headers: $own)->assertStatus(200);
        $this->assertSame(['A class canceled.'], array_column((array) $refunds->json('items'), 'reason'));
        $later = $this->callOperation('GET', $path.'/refunds?limit=1&cursor='.urlencode((string) $refunds->json('nextCursor')), headers: $own)->assertStatus(200);
        $this->assertSame(['A fee waived.'], array_column((array) $later->json('items'), 'reason'), 'The oldest first.');

        $this->callOperation('GET', $path.'/paidLines', headers: $other)->assertStatus(403);
        $this->callOperation('GET', $path.'/refunds', headers: $other)->assertStatus(403);
    }

    public function test_an_adult_on_the_account_reads_the_payers_payment_with_a_personal_token_too_and_a_person_under_18_and_a_guardian_outside_it_read_none(): void
    {
        ['payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->people->household();
        $payment = $this->ledgerRows->pay($this->ledgerRows->invoice($payer, [4000]));
        $outside = $this->people->person();
        $this->assertTrue($this->app->make(GuardianshipRepository::class)->add($outside, $minor));
        [, $asAdult] = $this->signedIn(person: $adult);
        [, $adultsToken] = $this->signedInWithPersonalToken(person: $adult);
        [, $asMinor] = $this->signedIn(person: $minor);
        [, $asGuardian] = $this->signedIn(person: $outside);

        foreach ([$asAdult, $adultsToken] as $as) {
            $this->callOperation('GET', '/api/v1/payments/'.$payment->public_id, headers: $as)->assertStatus(200)->assertJsonPath('amount.amount', 4000);
            $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/payments', headers: $as)->assertStatus(200)->assertJsonPath('items.0.id', $payment->public_id);
        }
        // A person under 18 on it, and a guardian of theirs outside it.
        foreach ([$asMinor, $asGuardian] as $as) {
            $this->callOperation('GET', '/api/v1/payments/'.$payment->public_id, headers: $as)->assertStatus(403);
            $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/payments', headers: $as)->assertStatus(403);
            $this->callOperation('GET', '/api/v1/people/'.$payer->public_id, headers: $as)->assertStatus(403);
        }
    }

    public function test_the_payer_of_a_household_reads_an_adults_own_payment_and_balance(): void
    {
        ['payer' => $payer, 'adult' => $adult] = $this->people->household();
        $payment = $this->ledgerRows->pay($this->ledgerRows->invoice($adult, [900]), 1200);
        [, $asPayer] = $this->signedIn(person: $payer);

        $this->callOperation('GET', '/api/v1/payments/'.$payment->public_id, headers: $asPayer)->assertStatus(200)->assertJsonPath('payer.id', $adult->public_id);
        $this->callOperation('GET', '/api/v1/people/'.$adult->public_id.'/payments', headers: $asPayer)->assertStatus(200)->assertJsonPath('items.0.id', $payment->public_id);
        $this->callOperation('GET', '/api/v1/people/'.$adult->public_id, headers: $asPayer)->assertStatus(200)->assertJsonPath('balance.inCredit.amount', 300);
    }

    public function test_an_admin_lists_payments_and_one_payers_alone(): void
    {
        [, $as] = $this->signedIn([Permission::MoneyChargeView, Permission::MoneyPaymentView, Permission::MoneyRefundOrderView, Permission::MoneyAccountView, Permission::MembersPersonView]);
        $payer = $this->people->person();
        $first = $this->ledgerRows->pay($this->ledgerRows->invoice($payer, [100]));
        $second = $this->ledgerRows->pay($this->ledgerRows->invoice($payer, [200]));
        $this->ledgerRows->pay($this->ledgerRows->invoice(amounts: [300]));

        $items = (array) $this->callOperation('GET', '/api/v1/payments?personId='.$payer->public_id, headers: $as)->assertStatus(200)->json('items');

        $this->assertSame([$second->public_id, $first->public_id], array_map(static fn (array $item): string => (string) $item['id'], $items));
        $this->callOperation('GET', '/api/v1/payments?limit=1', headers: $as)->assertStatus(200)->assertJsonCount(1, 'items');
        [, $member] = $this->signedIn();
        $this->callOperation('GET', '/api/v1/payments', headers: $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_in_a_page_of_payments_of_two_payers_with_credit_each_payment_is_left_its_own_payers_credit(): void
    {
        [$admin, $as] = $this->signedIn([Permission::MoneyChargeView, Permission::MoneyPaymentView, Permission::MoneyRefundOrderView, Permission::MoneyAccountView, Permission::MembersPersonView]);
        $one = $this->people->person();
        $other = $this->people->person();
        // The other payer's credit is the older, so a payout taken from the oldest credit of anyone would take theirs.
        $second = $this->ledgerRows->pay($this->ledgerRows->invoice($other, [1000]), 1500);
        $first = $this->ledgerRows->pay($this->ledgerRows->invoice($one, [1000]), 1300);
        $order = $this->ledger()->orderPayout($one, $this->ledgerRows->money(200), LedgerExternalMethod::Transfer, null, ActedBy::person($admin));
        $this->assertInstanceOf(CreditPayoutOrder::class, $order);
        $this->assertInstanceOf(CreditPayout::class, $this->ledger()->confirmPayout($order, ActedBy::person($admin)));

        $items = array_column((array) $this->callOperation('GET', '/api/v1/payments?limit=20', headers: $as)->assertStatus(200)->json('items'), null, 'id');

        $this->assertArrayHasKey($first->public_id, $items);
        $this->assertArrayHasKey($second->public_id, $items);
        $this->assertSame(300, $items[$first->public_id]['leftAsCredit']['amount'] ?? null);
        $this->assertSame(500, $items[$second->public_id]['leftAsCredit']['amount'] ?? null);
        foreach ([$first, $second] as $payment) {
            $alone = $this->callOperation('GET', '/api/v1/payments/'.$payment->public_id, headers: $as)->assertStatus(200);
            $this->assertSame([$alone->json('leftAsCredit'), $alone->json('awaitingDecision')], [$items[$payment->public_id]['leftAsCredit'], $items[$payment->public_id]['awaitingDecision']], 'A row of the page is what the payment read alone is.');
        }
        $reader = $this->app->make(LedgerReader::class);
        $left = static fn (array $credits): array => array_map(static fn (array $credit): int => $credit['left'], $credits);
        $together = $reader->creditsOfEach([$first, $second]);
        $this->assertSame([[100], [500]], [$left($together[$first->id] ?? []), $left($together[$second->id] ?? [])], 'Each payer\'s payout comes off their own credit alone.');
        $this->assertSame([$left($reader->creditsOf($first)), $left($reader->creditsOf($second))], [$left($together[$first->id] ?? []), $left($together[$second->id] ?? [])], 'Read together, each is left what it is read alone.');
    }

    public function test_a_payout_of_credit_is_ordered_then_confirmed_once_and_spends_the_credit_then(): void
    {
        [$admin, $as] = $this->signedIn([Permission::MoneyCreditPayoutOrderCreate, Permission::MoneyCreditPayoutOrderConfirm, Permission::MoneyCreditPayoutOrderView, Permission::MoneyPaymentReleaseCredit, Permission::MoneyInvoiceView, Permission::MoneyAccountView, Permission::MembersPersonView]);
        $payer = $this->people->person();
        $this->ledgerRows->pay($this->ledgerRows->invoice($payer, [1000]), 1400);
        $reader = $this->app->make(LedgerReader::class);
        $body = ['amount' => ['amount' => 300, 'currency' => self::CURRENCY], 'method' => 'transfer', 'note' => 'To the account on file.'];
        $rows = static fn (): array => [DB::table('credits')->count(), DB::table('payment_allocations')->count(), DB::table('credit_payouts')->count()];

        $this->callOperationFromRead('POST', '/api/v1/people/'.$payer->public_id.'/creditPayoutOrders', [...$body, 'amount' => ['amount' => 401, 'currency' => self::CURRENCY]], $as)->assertStatus(422)->assertJsonPath('error.code', 'notEnoughCredit');
        $before = $rows();
        $ordered = $this->callOperationFromRead('POST', '/api/v1/people/'.$payer->public_id.'/creditPayoutOrders', $body, [...$as, 'Idempotency-Key' => 'payout-'.self::idempotencyKey()])->assertStatus(201)
            ->assertJsonPath('amount.amount', 300)->assertJsonPath('method', 'transfer')->assertJsonPath('confirmedAt', null);
        $this->assertSame($before, $rows(), 'An order writes nothing to the ledger.');
        $this->assertSame(400, $reader->balance($payer)->inCredit->amount);

        $orderId = (string) $ordered->json('id');
        $confirm = fn (array $headers): TestResponse => $this->callOperationFromRead('POST', '/api/v1/creditPayoutOrders/'.$orderId.'/confirm', null, $headers);
        $confirm($as)->assertStatus(201)->assertJsonPath('id', $orderId)->assertJsonPath('amount.amount', 300);
        $this->assertContains(['recent', 'confirmCreditPayout', [$orderId]], array_map(static fn (array $asked): array => [$asked[0]->value, $asked[1], $asked[2]], $this->reauthentications->asked), 'A standing reauthentication is asked for, for this order.');
        $confirm($as)->assertStatus(201);

        $this->assertSame(1, $this->stored(CreditPayout::class)->where('credit_payout_order_id', $this->stored(CreditPayoutOrder::class)->where('public_id', $orderId)->sole()->id)->count(), 'Confirmed once.');
        $this->assertSame(100, $reader->balance($payer)->inCredit->amount, 'The credit is spent once, by the order\'s amount.');
        $this->assertSame($admin->id, $this->stored(CreditPayout::class)->latest('id')->firstOrFail()->confirmed_by_person_id);
        $second = $this->callOperationFromRead('POST', '/api/v1/people/'.$payer->public_id.'/creditPayoutOrders', [...$body, 'amount' => ['amount' => 100, 'currency' => self::CURRENCY]], $as)->assertStatus(201);
        $this->ledger()->spendCredit($this->ledgerRows->invoice($payer, [80]));
        $this->callOperationFromRead('POST', '/api/v1/creditPayoutOrders/'.$second->json('id').'/confirm', null, $as)->assertStatus(422)->assertJsonPath('error.code', 'notEnoughCredit');
        [, $member] = $this->signedIn();
        $this->callOperationFromRead('POST', '/api/v1/creditPayoutOrders/'.$second->json('id').'/confirm', null, $member)->assertStatus(403);
    }

    public function test_a_reauthentication_asked_for_one_payout_order_names_it_and_then_stands_for_another(): void
    {
        $this->app->forgetInstance(ReauthenticationVerifier::class);
        $made = $this->callers->signedIn();
        $this->app->make(SignInSessionRepository::class)->verifyFactor($made['session'], SignInFactor::AuthenticatorCode);
        $this->grantPermissionsTo($made['person'], [Permission::MoneyCreditPayoutOrderCreate, Permission::MoneyCreditPayoutOrderConfirm, Permission::MoneyCreditPayoutOrderView, Permission::MoneyPaymentReleaseCredit, Permission::MoneyAccountView, Permission::MembersPersonView]);
        $payer = $this->people->person(name: 'Sample Payer');
        $this->ledgerRows->pay($this->ledgerRows->invoice($payer, [1000]), 1500);
        $first = $this->ledger()->orderPayout($payer, $this->ledgerRows->money(200), LedgerExternalMethod::Check, null, ActedBy::person($made['person']));
        $second = $this->ledger()->orderPayout($payer, $this->ledgerRows->money(100), LedgerExternalMethod::Cash, null, ActedBy::person($made['person']));
        $this->assertInstanceOf(CreditPayoutOrder::class, $first);
        $this->assertInstanceOf(CreditPayoutOrder::class, $second);

        $asked = $this->callOperationFromRead('POST', '/api/v1/tokens/current/requestReauthentication', [
            'operationId' => 'confirmCreditPayout',
            'pathParameters' => ['creditPayoutOrderId' => $first->public_id],
            'redirectUri' => $made['client']->redirect_uris[0],
            'state' => 'state-of-the-sample-client',
        ], $made['headers'])->assertStatus(201);
        $reauthentication = $this->stored(Reauthentication::class)->where('public_id', $asked->json('id'))->sole();
        $session = $this->stored(SignInSession::class)->whereKey($reauthentication->sign_in_session_id)->sole();
        $this->assertSame(['A payout of $2.00 to Sample Payer by check'], $this->app->make(ReauthenticationWords::class)->records($reauthentication), 'The reauthentication\'s page names the amount and the person, from the order.');
        $this->assertInstanceOf(Reauthentication::class, $this->app->make(ReauthenticationRepository::class)->grant($reauthentication, $session, SignInFactor::AuthenticatorCode));

        $this->callOperationFromRead('POST', '/api/v1/creditPayoutOrders/'.$first->public_id.'/confirm', null, $made['headers'])->assertStatus(201);
        $this->callOperationFromRead('POST', '/api/v1/creditPayoutOrders/'.$second->public_id.'/confirm', null, $made['headers'])->assertStatus(201);
        $this->assertSame(1, $this->stored(CreditPayout::class)->where('credit_payout_order_id', $second->id)->count(), 'The reauthentication stands for the second order as well.');
    }
}
