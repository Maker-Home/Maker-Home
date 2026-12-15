<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PaymentReports;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PaymentDisputeState;
use App\Enums\Integrations\PaymentReportType;
use App\Enums\Integrations\PaymentStatus;
use App\Enums\Integrations\PluginState;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Ledger\LedgerExternalMethod;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Enums\Payments\PaymentsMethodEnd;
use App\Listeners\Registrations\CancelRegistrationsOfCanceledSession;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\Ledger\RefundCredit;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Models\Payments\PaymentMethod;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Audit\MigrationWindow;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\PaymentReports\RefundCreditOnFailureColumn;
use App\Services\PaymentReports\RefundOrders;
use App\Services\PaymentReports\RefundWorker;
use App\Services\Payments\PaymentMethods;
use App\Services\Registrations\RegistrationReader;
use App\Services\Registrations\Registrations;
use App\Services\Sessions\SessionRepository;
use App\Support\ActedBy;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Ledger\NewPayment;
use App\Support\Memberships\Money;
use App\Support\Payments\PaymentsSettings;
use App\Support\Refusal;
use App\Support\Sessions\SeatsTaken;
use App\Support\Sessions\SessionTermsSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\FakePaymentGateway;
use Tests\Support\Payments\GivenPaymentPluginUses;

/**
 * A person's own cancel whose money cannot go back to the method that paid becomes credit they can spend
 * at once (docs/design.md EVT-7, PAY-10, PAY-32, PAY-41): the cancel goes through and the seat is freed,
 * and the share of a seat paid in cash, by check or by a payment recorded by hand, of a credit spent, of a
 * payment whose plugin is switched off and of a share a whole-only company cannot give back, is held as
 * credit of who paid, shown in the payer's credit and in the answer's `heldAsCredit`, alike in a repeat and
 * a read. A line paid part by card and part in cash gives the card's part back to the card and the cash
 * part as credit. A disputed charge still refuses the cancel, and a late cancel with no share gives
 * nothing. A refund the cancel ordered that the company declines later, or that an admin settles by hand
 * as not given back, becomes credit once, however often it is worked; a success reported after that is
 * recorded without giving the money twice. The credit pays the next invoice by itself and the treasurer
 * pays it out by hand. An admin's cancel of a cash seat, and a refund an admin's cancel ordered that
 * fails, give no credit. A session canceled afterwards gives nothing twice. While the migration that keeps
 * whether a refund that fails becomes credit is pending, a failure gives no credit. Payments, so each
 * protection has its test; the clock stands still.
 */
final class OwnCancelCreditTest extends RegistrationsTestCase
{
    /** The member's price of the class, in minor units. */
    private const int PRICE = 2500;

    /** The share a cancel past the deadline gives back, in whole percent. */
    private const int SHARE = 40;

    public function test_a_seat_paid_in_cash_canceled_in_the_window_is_held_as_credit_and_frees_the_seat(): void
    {
        $session = $this->membersClass(seats: 2, price: self::PRICE);
        $person = $this->member(null);
        $registration = $this->owingRegistration($session, $person);
        $cash = $this->outside($person, $registration, LedgerPaymentMethod::Cash);
        [, $as] = $this->signedIn(person: $person);
        $key = ['Idempotency-Key' => 'cancel-'.$this->unknownId()->value];

        $first = $this->cancel($registration, $as, $key)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('registration.state', 'canceled')
            ->assertJsonPath('heldAsCredit.amount', self::PRICE)
            ->assertJsonPath('canceled.0.heldAsCredit.amount', self::PRICE)
            ->assertJsonPath('givenBack', null);

        $this->assertSame([$session->id => 0], $this->app->make(SeatsTaken::class)->of([$session->id]), 'The seat is freed.');
        $this->assertSame(0, $this->stored(RefundOrder::class)->where('payment_id', $cash->id)->count(), 'Nothing is ordered of cash.');
        $credit = $this->stored(Credit::class)->where('given_back_of_line_id', $this->lineOf($registration)->id)->sole();
        $this->assertSame([$person->id, self::PRICE, $cash->id, false], [$credit->payer_person_id, $credit->amount, $credit->from_payment_id, $credit->awaiting_decision]);
        $this->assertStringStartsWith('Credit from a canceled registration: ', $credit->reason);
        $void = $this->stored(InvoiceAdjustment::class)->where('invoice_line_id', $this->lineOf($registration)->id)->sole();
        $this->assertSame([LedgerAdjustmentType::Void, self::PRICE, null], [$void->type, $void->amount, $void->made_by_person_id], 'A void of the system\'s.');
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/account', headers: $as)->assertStatus(200)->assertJsonPath('inCredit.amount', self::PRICE);
        $this->assertSame($first->json(), $this->cancel($registration, $as, $key)->assertStatus(200)->json(), 'A repeat answers the first.');
        $this->cancel($registration, $as)->assertStatus(200)->assertJsonPath('heldAsCredit.amount', self::PRICE);
        $this->assertSame(1, $this->stored(Credit::class)->where('payer_person_id', $person->id)->count(), 'Credited once.');
    }

    public function test_a_seat_paid_by_check_or_by_a_transfer_recorded_by_hand_is_held_as_credit(): void
    {
        foreach ([LedgerExternalMethod::Check, LedgerExternalMethod::Transfer] as $method) {
            $person = $this->member(null);
            $registration = $this->owingRegistration($this->membersClass(price: self::PRICE), $person);
            $invoice = $this->stored(Invoice::class)->whereKey($registration->invoice_id)->sole();
            $paid = DB::transaction(fn (): Payment|Refusal => $this->app->make(Ledger::class)->recordExternalPayment($invoice, new Money(self::PRICE, self::CURRENCY), $method, $this->ledgerRows->day(0), 'At the desk.', ActedBy::person($this->people->person())));
            $this->assertInstanceOf(Payment::class, $paid);
            [, $as] = $this->signedIn(person: $person);

            $this->cancel($registration, $as)->assertStatus(200)->assertJsonPath('heldAsCredit.amount', self::PRICE);

            $this->assertSame(self::PRICE, $this->inCredit($person), $method->value);
            $this->assertSame($paid->id, $this->stored(Credit::class)->where('payer_person_id', $person->id)->sole()->from_payment_id);
        }
    }

    public function test_a_seat_paid_by_credit_spent_gives_that_credit_back_to_whose_it_was(): void
    {
        $person = $this->member(null);
        $given = DB::transaction(fn (): mixed => $this->app->make(Ledger::class)->giveCredit($person, new Money(self::PRICE, self::CURRENCY), 'A sample credit.'));
        $this->assertInstanceOf(Credit::class, $given);
        // The admin's registration spends the person's credit on the invoice it leaves to pay (PAY-32).
        $registration = $this->owingRegistration($this->membersClass(price: self::PRICE), $person);
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($this->stored(Invoice::class)->whereKey($registration->invoice_id)->sole())->owed());
        $this->assertSame(0, $this->inCredit($person));
        [, $as] = $this->signedIn(person: $person);

        $this->cancel($registration, $as)->assertStatus(200)->assertJsonPath('heldAsCredit.amount', self::PRICE);

        $back = $this->stored(Credit::class)->where('given_back_of_line_id', $this->lineOf($registration)->id)->sole();
        $this->assertSame([$person->id, null, self::PRICE], [$back->payer_person_id, $back->from_payment_id, $back->amount]);
        $this->assertSame(self::PRICE, $this->inCredit($person));
    }

    public function test_a_seat_whose_plugin_is_switched_off_is_held_as_credit(): void
    {
        [$registration, $person] = $this->paidMember($this->membersClass(price: self::PRICE));
        $payment = $this->paymentOf($registration);
        $this->switchOff();
        [, $as] = $this->signedIn(person: $person);

        $this->cancel($registration, $as)->assertStatus(200)->assertJsonPath('heldAsCredit.amount', self::PRICE)->assertJsonPath('refundOrderId', null);

        $this->assertSame(0, $this->stored(RefundOrder::class)->where('payment_id', $payment->id)->count(), 'The order the plugin refused is undone.');
        $this->assertSame($payment->id, $this->stored(Credit::class)->where('payer_person_id', $person->id)->sole()->from_payment_id);
        $this->assertSame(self::PRICE, $this->inCredit($person));
    }

    public function test_a_share_a_whole_only_company_cannot_give_back_is_held_as_credit_and_the_rest_stays_paid(): void
    {
        $this->settings->set(SessionTermsSettings::CANCELLATION_FEE_PERCENT, 100 - self::SHARE);
        $abilities = array_values(array_filter(PaymentAbility::cases(), static fn (PaymentAbility $ability): bool => $ability !== PaymentAbility::RefundsInPart));
        $wholeOnly = $this->fakePlugin(['abilities' => array_map(static fn (PaymentAbility $ability): string => $ability->value, $abilities)]);
        $person = $this->member(null);
        $this->savedFake($person, $wholeOnly);
        $registration = $this->registrations->registered($this->soon(), $person)->registrations[0];
        $this->work();
        [, $as] = $this->signedIn(person: $person);

        $this->cancel($registration, $as)->assertStatus(200)->assertJsonPath('heldAsCredit.amount', 1000)->assertJsonPath('givenBack', null);

        $this->assertSame(0, $this->stored(RefundOrder::class)->where('person_id', $person->id)->count());
        $this->assertSame(1000, $this->inCredit($person), 'The share alone.');
    }

    public function test_a_line_paid_part_by_card_and_part_in_cash_gives_the_card_part_to_the_card_and_the_cash_part_as_credit(): void
    {
        $person = $this->member();
        $registration = $this->owingRegistration($this->membersClass(price: self::PRICE), $person);
        $cash = $this->cashFor($person, 1000, [$this->lineOf($registration)]);
        [, $as] = $this->signedIn(person: $person);
        $invoice = $this->stored(Invoice::class)->whereKey($registration->invoice_id)->sole();
        $this->payInvoiceFromRead($invoice->public_id, [...$as, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value])->assertStatus(202);
        $this->work();

        $this->cancel($registration, $as)->assertStatus(200)->assertJsonPath('givenBack.amount', self::PRICE - 1000)->assertJsonPath('heldAsCredit.amount', 1000);

        $order = $this->stored(RefundOrder::class)->where('person_id', $person->id)->sole();
        $this->assertSame([self::PRICE - 1000, true], [$order->amount, $order->credit_on_failure], 'The card\'s part goes back to the card, as credit if that fails.');
        $this->assertSame($cash->id, $this->stored(Credit::class)->where('payer_person_id', $person->id)->sole()->from_payment_id);
        $this->work();
        $this->assertSame(PaymentReportsRefundState::Succeeded, $this->stored(RefundOrder::class)->whereKey($order->id)->sole()->state);
        $this->assertSame(1000, $this->inCredit($person));
    }

    public function test_a_disputed_charge_still_refuses_the_cancel_even_with_its_plugin_switched_off(): void
    {
        [$registration, $person] = $this->paidMember($this->membersClass(price: self::PRICE));
        $this->dispute($this->chargeOf($registration));
        [, $as] = $this->signedIn(person: $person);

        $this->cancel($registration, $as)->assertStatus(409)->assertJsonPath('error.code', 'paymentDisputed');
        $this->switchOff();
        $refused = $this->cancel($registration, $as);

        $this->assertNotSame(200, $refused->status());
        $this->assertNull($this->stored(Registration::class)->whereKey($registration->id)->sole()->canceled_at, 'The dispute decides.');
        $this->assertSame(0, $this->stored(Credit::class)->where('payer_person_id', $person->id)->count());
    }

    public function test_a_late_cancel_with_no_share_gives_nothing_and_frees_the_seat(): void
    {
        $person = $this->member(null);
        $session = $this->soon();
        $registration = $this->owingRegistration($session, $person);
        $this->outside($person, $registration, LedgerPaymentMethod::Cash);
        [, $as] = $this->signedIn(person: $person);

        $this->cancel($registration, $as)->assertStatus(200)->assertJsonPath('heldAsCredit', null)->assertJsonPath('givenBack', null);

        $this->assertSame([$session->id => 0], $this->app->make(SeatsTaken::class)->of([$session->id]));
        $this->assertSame(0, $this->stored(Credit::class)->where('payer_person_id', $person->id)->count());
    }

    public function test_a_refund_declined_later_becomes_credit_once_however_often_it_is_worked(): void
    {
        [$registration, $person] = $this->paidMember($this->membersClass(price: self::PRICE));
        $this->provider->refundsEnd[$this->chargeOf($registration)->public_id] = 'neverWorks';
        [, $as] = $this->signedIn(person: $person);
        $this->cancel($registration, $as)->assertStatus(200)->assertJsonPath('givenBack.amount', self::PRICE)->assertJsonPath('heldAsCredit', null);
        $order = $this->stored(RefundOrder::class)->where('person_id', $person->id)->sole();

        $this->work();
        $this->assertSame(PaymentReportsRefundState::Failed, $this->stored(RefundOrder::class)->whereKey($order->id)->sole()->state);
        $this->app->make(RefundWorker::class)->carryOut($order->public_id);
        $this->work();

        $credit = $this->stored(Credit::class)->where('payer_person_id', $person->id)->sole();
        $this->assertSame([self::PRICE, $order->payment_id], [$credit->amount, $credit->from_payment_id]);
        $this->assertStringStartsWith('Credit from a refund that failed: ', $credit->reason);
        $this->assertSame(self::PRICE, $this->inCredit($person));
        $this->cancel($registration, $as)->assertStatus(200)->assertJsonPath('heldAsCredit.amount', self::PRICE);
    }

    public function test_a_refund_settled_by_hand_as_not_given_back_becomes_credit(): void
    {
        [$registration, $person] = $this->paidMember($this->membersClass(price: self::PRICE));
        $this->provider->refundsEnd[$this->chargeOf($registration)->public_id] = 'pending';
        $this->registrations->canceled($registration, $person);
        $this->work();
        $this->travel(PaymentsSettings::DEFAULT_STUCK_AFTER_SECONDS + 1)->seconds();
        $order = $this->stored(RefundOrder::class)->where('person_id', $person->id)->sole();

        $settled = DB::transaction(fn (): RefundOrder|Refusal => $this->app->make(RefundWorker::class)->settleByHand($order, null, null));

        $this->assertInstanceOf(RefundOrder::class, $settled);
        $this->assertSame(PaymentReportsRefundState::Failed, $settled->state);
        $this->assertSame(self::PRICE, $this->inCredit($person));
    }

    public function test_a_success_reported_after_the_failure_and_settled_by_hand_takes_the_credit_back_once_and_gives_nothing_twice(): void
    {
        [$registration, $person] = $this->paidMember($this->membersClass(price: self::PRICE));
        $this->provider->refundsEnd[$this->chargeOf($registration)->public_id] = 'neverWorks';
        [, $as] = $this->signedIn(person: $person);
        $this->cancel($registration, $as)->assertStatus(200);
        $this->work();
        $order = $this->stored(RefundOrder::class)->where('person_id', $person->id)->sole();
        $this->assertSame(self::PRICE, $this->inCredit($person));
        DB::transaction(function () use ($order): void {
            $fresh = $this->stored(RefundOrder::class)->whereKey($order->id)->lockForUpdate()->sole();
            $fresh->forceFill(['reported_outcome' => PaymentStatus::Succeeded, 'reported_at' => CarbonImmutable::now()]);
            $fresh->save();
        });

        // As a treasurer settles it, from what the payment company's own records show.
        $settled = DB::transaction(fn (): RefundOrder|Refusal => $this->app->make(RefundWorker::class)->settleByHand($this->stored(RefundOrder::class)->whereKey($order->id)->sole(), 'fake-re-later', $this->ledgerRows->day(0)));
        $again = DB::transaction(fn (): RefundOrder|Refusal => $this->app->make(RefundWorker::class)->settleByHand($this->stored(RefundOrder::class)->whereKey($order->id)->sole(), 'fake-re-later', $this->ledgerRows->day(0)));

        $this->assertInstanceOf(RefundOrder::class, $settled);
        $this->assertInstanceOf(Refusal::class, $again, 'Settled once, it is not settled again.');
        $stored = $this->stored(RefundOrder::class)->whereKey($order->id)->sole();
        $this->assertSame([PaymentReportsRefundState::Succeeded, null, null], [$stored->state, $stored->failure_reason, $stored->reported_outcome]);
        $refund = $this->stored(Refund::class)->where('reference', $order->public_id)->sole();
        $credit = $this->stored(Credit::class)->where('payer_person_id', $person->id)->sole();
        $this->assertSame(self::PRICE, (int) $this->stored(RefundCredit::class)->where('credit_id', $credit->id)->sum('amount'), 'The credit is taken back, once.');
        $this->assertSame([0, 0], [$refund->unapplied_amount, $this->inCredit($person)], 'Nothing is given twice.');
        $this->cancel($registration, $as)->assertStatus(200)->assertJsonPath('givenBack.amount', self::PRICE)->assertJsonPath('heldAsCredit', null);
    }

    public function test_a_plugin_whose_build_faults_refuses_the_cancel_as_unavailable_and_writes_nothing(): void
    {
        [$registration, $person] = $this->paidMember($this->membersClass(price: self::PRICE));
        $this->app->bind(FakePaymentGateway::class, static fn (): never => throw new \RuntimeException('The plugin could not be built.'));
        $this->forgetCancels();
        $this->app->forgetInstance(PluginRegistry::class);
        [, $as] = $this->signedIn(person: $person);

        $this->assertRefusedAndUntouched($registration, $person, $this->cancel($registration, $as));
    }

    public function test_a_plugin_whose_files_do_not_fit_refuses_the_cancel_as_unavailable_and_writes_nothing(): void
    {
        [$registration, $person] = $this->paidMember($this->membersClass(price: self::PRICE));
        $manifest = $this->folders->root.'/'.$this->plugin->name().'/manifest.json';
        $read = json_decode((string) file_get_contents($manifest), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($read);
        file_put_contents($manifest, json_encode([...$read, 'contractVersion' => 999], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $this->swap(PluginFolders::class, new PluginFolders([$this->folders->root, base_path('tests/Support/Integrations/Plugins')], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
        $this->forgetCancels();
        [, $as] = $this->signedIn(person: $person);

        $this->assertRefusedAndUntouched($registration, $person, $this->cancel($registration, $as));
    }

    public function test_a_refusal_outside_the_three_that_make_credit_refuses_the_cancel(): void
    {
        $this->assertSame([RefusalCode::NotRefundableHere, RefusalCode::PluginNotOffered, RefusalCode::PartRefundNotOffered], Registrations::CREDITED_REFUSALS, 'Credit is made for these alone.');
        [$registration, $person] = $this->paidMember($this->membersClass(price: self::PRICE));
        $charge = $this->chargeOf($registration);
        // The charge is disputed the moment the order is written, so its confirmation is refused, and the
        // dispute is undone with the savepoint: only the code of the refusal stands between it and credit.
        $this->app->make('events')->listen('eloquent.created: '.RefundOrder::class, function () use ($charge): void {
            $this->dispute($charge);
        });
        [, $as] = $this->signedIn(person: $person);

        $this->cancel($registration, $as)->assertStatus(409)->assertJsonPath('error.code', 'paymentDisputed');

        $this->assertNull($this->stored(Registration::class)->whereKey($registration->id)->sole()->canceled_at);
        $this->assertSame(0, $this->stored(Credit::class)->where('payer_person_id', $person->id)->count());
    }

    public function test_the_credit_pays_the_next_invoice_by_itself_and_the_rest_is_paid_out_by_the_treasurer(): void
    {
        $person = $this->member(null);
        $registration = $this->owingRegistration($this->membersClass(price: self::PRICE), $person);
        $this->outside($person, $registration, LedgerPaymentMethod::Cash);
        $this->registrations->canceled($registration, $person);
        $dues = $this->ledgerRows->invoice($person, [1000]);

        $this->assertSame(1000, DB::transaction(fn (): int|Refusal => $this->app->make(Ledger::class)->spendCredit($dues)));
        $this->assertSame(0, $this->app->make(LedgerReader::class)->figures([$this->app->make(LedgerReader::class)->linesOf($dues)[0]->id])[$this->app->make(LedgerReader::class)->linesOf($dues)[0]->id]->owed());
        $this->assertSame(self::PRICE - 1000, $this->inCredit($person));
        [, $treasurer] = $this->signedIn([Permission::MoneyCreditPayoutOrderCreate, Permission::MoneyCreditPayoutOrderConfirm, Permission::MoneyCreditPayoutOrderView, Permission::MoneyPaymentReleaseCredit, Permission::MoneyAccountView, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        $ordered = $this->callOperationFromRead('POST', '/api/v1/people/'.$person->public_id.'/creditPayoutOrders', ['amount' => ['amount' => self::PRICE - 1000, 'currency' => self::CURRENCY], 'method' => 'cash', 'note' => 'Handed over at the desk.'], [...$treasurer, 'Idempotency-Key' => 'payout-'.$this->unknownId()->value])->assertStatus(201);
        $this->callOperationFromRead('POST', '/api/v1/creditPayoutOrders/'.$ordered->json('id').'/confirm', null, $treasurer)->assertStatus(201);

        $this->assertSame(0, $this->inCredit($person));
    }

    public function test_an_admins_cancel_of_a_cash_seat_gives_no_credit_and_a_refund_an_admins_cancel_ordered_that_fails_gives_none(): void
    {
        $person = $this->member(null);
        $cashSeat = $this->owingRegistration($this->membersClass(price: self::PRICE), $person);
        $this->outside($person, $cashSeat, LedgerPaymentMethod::Cash);
        [$cardSeat, $cardHolder] = $this->paidMember($this->membersClass(price: self::PRICE));
        $this->provider->refundsEnd[$this->chargeOf($cardSeat)->public_id] = 'neverWorks';
        [, $admin] = $this->signedIn([Permission::EventsSessionPurchaseDelete, Permission::EventsRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsRegistrationCancel]);

        $this->cancel($cashSeat, $admin)->assertStatus(200);
        $this->cancel($cardSeat, $admin)->assertStatus(200);
        $this->work();

        $order = $this->stored(RefundOrder::class)->where('person_id', $cardHolder->id)->sole();
        $this->assertSame([self::PRICE, PaymentReportsRefundState::Failed, false], [$order->amount, $order->state, $order->credit_on_failure]);
        $this->assertSame(0, $this->stored(Credit::class)->whereIn('payer_person_id', [$person->id, $cardHolder->id])->count(), 'No credit.');
    }

    public function test_an_event_canceled_after_an_own_cancels_credit_gives_nothing_twice(): void
    {
        $this->settings->set(SessionTermsSettings::CANCELLATION_FEE_PERCENT, 100 - self::SHARE);
        $person = $this->member(null);
        $session = $this->soon();
        $registration = $this->owingRegistration($session, $person);
        $this->outside($person, $registration, LedgerPaymentMethod::Cash);
        $this->registrations->canceled($registration, $person);
        $this->assertSame(1000, $this->inCredit($person));

        $this->cancelSession($session);
        $this->cancelSession($session);

        $this->assertSame(1000, $this->inCredit($person), 'The credit stands once.');
        $this->assertSame(1, $this->stored(Credit::class)->where('payer_person_id', $person->id)->count());
        $this->assertSame(0, $this->stored(RefundOrder::class)->where('person_id', $person->id)->count(), 'Cash is not ordered back.');
    }

    public function test_a_refund_that_fails_while_the_column_is_pending_gives_no_credit(): void
    {
        [$registration, $person] = $this->paidMember($this->membersClass(price: self::PRICE));
        $this->provider->refundsEnd[$this->chargeOf($registration)->public_id] = 'neverWorks';
        $window = $this->app->make(MigrationWindow::class);

        $window->during(static function (): void {
            DB::statement('ALTER TABLE refund_orders DROP COLUMN credit_on_failure');
        });
        try {
            $this->forgetCancels();
            $canceled = $this->app->make(Registrations::class)->cancel($registration, ActedBy::person($person), false, 'A sample cancel.');
            $this->assertNotInstanceOf(Refusal::class, $canceled);
            $this->work();

            $this->assertSame(PaymentReportsRefundState::Failed, $this->stored(RefundOrder::class)->where('person_id', $person->id)->sole()->state);
            $this->assertSame(0, $this->stored(Credit::class)->where('payer_person_id', $person->id)->count(), 'No credit, as before.');
        } finally {
            // The migration's own statement puts the column back for the tests after this one.
            $window->during(static function (): void {
                DB::statement('ALTER TABLE refund_orders ADD COLUMN credit_on_failure boolean NOT NULL DEFAULT false');
                DB::statement('ALTER TABLE refund_orders ALTER COLUMN credit_on_failure DROP DEFAULT');
            });
            $this->forgetCancels();
        }
    }

    /**
     * Assert a cancel was refused as unavailable, with words to try again, and wrote nothing.
     *
     * @param  Registration  $registration  The registration.
     * @param  Person  $person  Its person.
     * @param  TestResponse<Response>  $refused  The cancel's answer.
     */
    private function assertRefusedAndUntouched(Registration $registration, Person $person, TestResponse $refused): void
    {
        $refused->assertJsonPath('error.code', 'unavailable');
        $this->assertStringContainsString('Try again in a few minutes.', (string) $refused->json('error.message'));
        $this->assertNull($this->stored(Registration::class)->whereKey($registration->id)->sole()->canceled_at, 'Nothing is canceled.');
        $this->assertSame(0, $this->stored(Credit::class)->where('payer_person_id', $person->id)->count(), 'No credit.');
        $this->assertSame(0, $this->stored(RefundOrder::class)->where('person_id', $person->id)->count(), 'No order.');
    }

    /**
     * Cancel a registration through the operation.
     *
     * @param  Registration  $registration  The registration.
     * @param  array<string, string>  $as  Who calls.
     * @param  array<string, string>  $headers  More headers.
     * @return TestResponse<Response>
     */
    private function cancel(Registration $registration, array $as, array $headers = []): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/registrations/'.$registration->public_id.'/cancel', [], [...$as, ...$headers]);
    }

    /**
     * What a payer has in credit to spend, in minor units.
     *
     * @param  Person  $person  The payer.
     */
    private function inCredit(Person $person): int
    {
        return $this->app->make(LedgerReader::class)->balance($this->stored(Person::class)->whereKey($person->id)->sole())->inCredit->amount;
    }

    /**
     * A class for members that starts in ten hours, past its cancel deadline.
     */
    private function soon(): Session
    {
        $program = $this->ground->membersProgram($this->money(self::PRICE), 4);

        return $this->sessions->membersClass($this->ground->area(), $this->category, $program, CarbonImmutable::now()->addHours(10)->startOfHour()->toDateTimeImmutable());
    }

    /**
     * A member registered by themselves, their charge worked and the registration confirmed.
     *
     * @param  Session  $session  The session, with a price.
     * @return array{0: Registration, 1: Person}
     */
    private function paidMember(Session $session): array
    {
        $person = $this->member();
        $registration = $this->registrations->registered($session, $person)->registrations[0];
        $this->work();
        $this->assertNotNull($this->stored(Registration::class)->whereKey($registration->id)->sole()->confirmed_at);

        return [$registration, $person];
    }

    /**
     * A member registered for a session by an admin, owing its invoice.
     *
     * @param  Session  $session  The session, with a price.
     * @param  Person  $person  Who is registered.
     */
    private function owingRegistration(Session $session, Person $person): Registration
    {
        [, $admin] = $this->signedIn([Permission::EventsSessionPurchaseDelete, Permission::EventsRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsRegistrationCancel]);
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/registrations', ['personId' => $person->public_id, 'reason' => 'A sample reason.', 'withoutCharge' => false], [...$admin, 'Idempotency-Key' => 'admin-'.$this->unknownId()->value])
            ->assertStatus(201)->assertJsonPath('registrations.0.state', 'awaitingPayment');

        return $this->stored(Registration::class)->where('session_id', $session->id)->where('person_id', $person->id)->sole();
    }

    /**
     * Pay a registration whole by a payment made outside, as an admin records it.
     *
     * @param  Person  $payer  Who paid.
     * @param  Registration  $registration  The registration.
     * @param  LedgerPaymentMethod  $method  How.
     */
    private function outside(Person $payer, Registration $registration, LedgerPaymentMethod $method): Payment
    {
        $paid = DB::transaction(fn (): Payment|Refusal => $this->app->make(Ledger::class)->recordPayment(new NewPayment($payer, new Money(self::PRICE, self::CURRENCY), $method, 'outside.'.$this->unknownId()->value, $this->ledgerRows->day(0), $this->app->make(RegistrationReader::class)->linesOf($registration), recordedBy: $this->people->person())));
        $this->assertInstanceOf(Payment::class, $paid);
        $this->assertNotNull($this->stored(Registration::class)->whereKey($registration->id)->sole()->confirmed_at);

        return $paid;
    }

    /**
     * Record a payment in cash of some of a person's lines.
     *
     * @param  Person  $payer  Who paid.
     * @param  int  $amount  How much, in minor units.
     * @param  list<InvoiceLine>  $lines  The lines it pays.
     */
    private function cashFor(Person $payer, int $amount, array $lines): Payment
    {
        $cash = DB::transaction(fn (): Payment|Refusal => $this->app->make(Ledger::class)->recordPayment(new NewPayment($payer, new Money($amount, self::CURRENCY), LedgerPaymentMethod::Cash, 'cash.'.$this->unknownId()->value, $this->ledgerRows->day(0), $lines, recordedBy: $this->people->person())));
        $this->assertInstanceOf(Payment::class, $cash);

        return $cash;
    }

    /**
     * A registration's first line.
     *
     * @param  Registration  $registration  The registration.
     */
    private function lineOf(Registration $registration): InvoiceLine
    {
        $line = $this->app->make(RegistrationReader::class)->linesOf($registration)[0] ?? null;
        $this->assertInstanceOf(InvoiceLine::class, $line);

        return $line;
    }

    /**
     * The charge that paid a registration.
     *
     * @param  Registration  $registration  The registration.
     */
    private function chargeOf(Registration $registration): Charge
    {
        return $this->stored(Charge::class)->where('person_id', $registration->person_id)->orderBy('id')->firstOrFail();
    }

    /**
     * The payment that paid a registration's first line.
     *
     * @param  Registration  $registration  The registration.
     */
    private function paymentOf(Registration $registration): Payment
    {
        return $this->stored(Payment::class)->whereIn('id', DB::table('payment_allocations')->select('payment_id')->where('invoice_line_id', $this->lineOf($registration)->id))->sole();
    }

    /**
     * Record a dispute of a charge opened, as its payment company reports it.
     *
     * @param  Charge  $charge  The charge.
     */
    private function dispute(Charge $charge): void
    {
        $reference = (string) $charge->provider_reference;
        DB::transaction(function () use ($reference): void {
            $this->app->make(PaymentReports::class)->record($this->plugin, new PaymentReport(PaymentReportType::Dispute, str_replace('fake-ch-', 'fake-dp-', $reference), new \DateTimeImmutable('-1 hour'), chargeProviderReference: $reference, amount: new Money(self::PRICE, self::CURRENCY), disputeStatus: PaymentDisputeState::Opened));
        });
    }

    /**
     * Switch the fake payment plugin off, as an admin does once its saved methods are ended.
     */
    private function switchOff(): void
    {
        DB::transaction(function (): void {
            foreach ($this->stored(PaymentMethod::class)->where('plugin_id', $this->plugin->recordId)->whereNull('ended_at')->get() as $method) {
                $this->app->make(PaymentMethods::class)->end($method, PaymentsMethodEnd::Removed);
            }
        });
        $administration = $this->app->make(PluginAdministration::class);
        // Taken out of the payment settings first, as an admin would, so only what it still serves is asked.
        GivenPaymentPluginUses::remove($this->settings, $this->plugin);
        $changed = DB::transaction(fn (): InstalledPlugin|Refusal => $administration->changeState($this->installed($this->plugin->name()), PluginState::Off));
        $this->assertInstanceOf(InstalledPlugin::class, $changed);
        $this->forgetCancels();
    }

    /**
     * Cancel a session and run the listener on its hook, as a worker does.
     *
     * @param  Session  $session  The session.
     */
    private function cancelSession(Session $session): void
    {
        $stored = $this->stored(Session::class)->whereKey($session->id)->sole();
        if ($stored->canceled_at === null) {
            $this->assertInstanceOf(Session::class, $this->app->make(SessionRepository::class)->cancel($stored, 'The instructor is ill.'));
        }
        $hook = new HookAnnouncement($this->unknownId(), HookName::SessionCanceled, HookAnnouncement::VERSION, CarbonImmutable::now()->toDateTimeImmutable(), ['sessionId' => $session->public_id], [], [], null, null, null);
        $this->actors->actingAs(FakeActorContext::job('queuedJob:hooks'), function () use ($hook): bool {
            $this->app->make(CancelRegistrationsOfCanceledSession::class)->handle($hook);

            return true;
        });
    }

    /**
     * Forget the services that hold a plugin's state or a column's answer, so the next call makes them afresh.
     */
    private function forgetCancels(): void
    {
        foreach ([CancelRegistrationsOfCanceledSession::class, Registrations::class, RefundOrders::class, RefundWorker::class, RefundCreditOnFailureColumn::class] as $holder) {
            $this->app->forgetInstance($holder);
        }
    }
}
