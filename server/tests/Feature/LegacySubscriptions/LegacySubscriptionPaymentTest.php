<?php

declare(strict_types=1);

namespace Tests\Feature\LegacySubscriptions;

use App\Contracts\Capabilities\SubscriptionReport;
use App\Contracts\Memberships\MembershipRepository;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Integrations\SubscriptionReportType;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\LegacySubscriptions\HeldPaymentReason;
use App\Enums\LegacySubscriptions\LegacyShadowRowType;
use App\Enums\LegacySubscriptions\LegacySubscriptionLinkedBy;
use App\Enums\LegacySubscriptions\LegacySubscriptionStatus;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Tasks\TaskRecordType;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\LegacySubscriptions\HeldPayment;
use App\Models\LegacySubscriptions\LegacySubscription;
use App\Models\LegacySubscriptions\LegacySubscriptionReport;
use App\Services\Ledger\LedgerNotices;
use App\Services\Ledger\LedgerReader;
use App\Services\LegacySubscriptions\LegacyShadowRows;
use App\Services\LegacySubscriptions\LegacySubscriptionPayments;
use App\Services\LegacySubscriptions\LegacySubscriptions;
use App\Services\Memberships\MembershipDays;
use App\Services\People\SignInAddressService;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\PricedLine;
use App\Support\LegacySubscriptions\LegacySubscriptionSettings;
use App\Support\Memberships\Money;
use App\Support\Tasks\TaskListDeclarations;
use Psr\Clock\ClockInterface;
use Tests\Feature\Billing\MembershipTermDays;

/**
 * A payment that a payment company reports it took for a subscription it runs itself, through the door and
 * the worker (docs/design.md PAY-53 to PAY-57, PAY-59, INT-16): kept once in the subscription's history;
 * the member found by the subscription's id, else by the payer's sign-in address, which keeps the id,
 * linked by email; the membership's next term invoiced telling nobody and paid, so the paid-through day
 * moves, or the oldest line raised here and unpaid paid first; an old rate honored or left owed as the
 * setting says, and more than owed kept as credit; a receipt only where its setting says; a payment that
 * matches nobody, or no membership in force, held whole in the task list of unmatched payments; a payment of
 * a second subscription of one membership kept as credit awaiting a decision; a membership the import
 * source bills left with a shadow row alone; and a report of another type kept in the history and acted on
 * by nobody.
 */
final class LegacySubscriptionPaymentTest extends LegacySubscriptionsTestCase
{
    public function test_a_payment_matched_by_the_sign_in_address_links_the_subscription_and_pays_the_next_term_telling_nobody(): void
    {
        ['person' => $person, 'membership' => $membership, 'email' => $email, 'today' => $today] = $this->member();

        $this->send($this->paymentReport('I-SUB-ONE', 'PAY-ONE', 2500, strtoupper($email)));

        $subscription = $this->subscription('I-SUB-ONE');
        $this->assertSame([$person->id, $membership->id, LegacySubscriptionLinkedBy::Email, LegacySubscriptionStatus::Active], [$subscription->person_id, $subscription->membership_id, $subscription->linked_by, $subscription->status()]);
        $renewals = $this->renewals($person);
        $this->assertCount(1, $renewals, 'The next term is invoiced first.');
        $payment = $this->stored(Payment::class)->where('reference', LegacySubscriptionPayments::reference($this->plugin, 'PAY-ONE'))->sole();
        $this->assertSame([2500, $today], [$payment->amount, $payment->received_on]);
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($renewals[0])->owed(), 'The term is paid in full.');
        $line = $this->stored(InvoiceLine::class)->where('invoice_id', $renewals[0]->id)->sole();
        $this->assertSame([$membership->public_id, $today], [$line->for_record, $line->term_starts_on], 'The term starts the day after the last day paid for.');
        $this->assertSame($line->term_ends_on, $this->paidThrough($membership), 'The paid-through day moves to the end of the term paid.');
        $this->assertSame([], $this->noticesQueued($renewals[0]->public_id), 'Nobody is told of the invoice.');
        $this->assertSame([], $this->noticesQueued($payment->public_id), 'No receipt is sent while the setting says the payment company sends its own.');
        $this->assertSame(1, $this->hooksAbout('payment.succeeded', 'paymentId', $payment->public_id));
        $this->assertSame(1, $this->stored(LegacySubscriptionReport::class)->where('subscription_reference', 'I-SUB-ONE')->count());
    }

    public function test_the_same_report_twice_is_kept_and_recorded_once(): void
    {
        ['person' => $person, 'email' => $email] = $this->member();
        $report = $this->paymentReport('I-SUB-TWICE', 'PAY-TWICE', 2500, $email);

        $this->send($report);
        $this->send($report);

        $this->assertSame(1, $this->stored(LegacySubscriptionReport::class)->where('subscription_reference', 'I-SUB-TWICE')->count());
        $this->assertSame(1, $this->stored(Payment::class)->where('reference', LegacySubscriptionPayments::reference($this->plugin, 'PAY-TWICE'))->count());
        $this->assertCount(1, $this->renewals($person));
    }

    public function test_a_later_payment_matches_by_the_subscriptions_id_and_pays_the_term_after(): void
    {
        ['person' => $person, 'membership' => $membership, 'email' => $email] = $this->member();
        $this->send($this->paymentReport('I-SUB-NEXT', 'PAY-NEXT-1', 2500, $email));
        $first = $this->paidThrough($membership);

        $this->send($this->paymentReport('I-SUB-NEXT', 'PAY-NEXT-2', 2500, 'someone-else@example.org'));

        $this->assertCount(2, $this->renewals($person), 'A payer address that matches nobody does not matter once the id is on record.');
        $this->assertSame(MembershipTermDays::after((string) $first, 1), $this->stored(InvoiceLine::class)->where('invoice_id', $this->renewals($person)[1]->id)->sole()->term_starts_on);
        $this->assertGreaterThan((string) $first, (string) $this->paidThrough($membership));
        $this->assertSame(0, $this->stored(HeldPayment::class)->where('payment_reference', 'PAY-NEXT-2')->count());
    }

    public function test_the_oldest_term_line_raised_here_and_unpaid_is_paid_first(): void
    {
        ['person' => $person, 'membership' => $membership, 'email' => $email, 'today' => $today] = $this->member();
        $owed = $this->ledger()->raise(new NewInvoice($person, LedgerInvoiceType::ByHand, [
            new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, $membership->public_id, 'A term owed', new Money(2500, self::CURRENCY), new LineTerm($today, MembershipTermDays::after($today, 29)))),
        ], $today, reason: 'A term raised by hand.'));
        $this->assertInstanceOf(Invoice::class, $owed);

        $this->send($this->paymentReport('I-SUB-OWED', 'PAY-OWED', 2500, $email));

        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($owed)->owed());
        $this->assertCount(0, $this->renewals($person), 'Nothing new is invoiced while a term raised here is unpaid.');
        $this->assertSame(MembershipTermDays::after($today, 29), $this->paidThrough($membership));
    }

    public function test_less_than_the_price_is_honored_as_the_setting_says_and_otherwise_stays_owed(): void
    {
        ['person' => $honored, 'membership' => $honoredMembership, 'email' => $honoredEmail] = $this->member(3000);
        $before = $this->paidThrough($honoredMembership);
        $this->send($this->paymentReport('I-SUB-HONOR', 'PAY-HONOR', 2000, $honoredEmail));
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($this->renewals($honored)[0])->owed(), 'The old rate is honored by default: the difference is waived.');
        $this->assertGreaterThan((string) $before, (string) $this->paidThrough($honoredMembership));

        $this->settings->set(LegacySubscriptionSettings::HONORS_OLD_RATE, false);
        ['person' => $owing, 'membership' => $owingMembership, 'email' => $owingEmail] = $this->member(3000);
        $kept = $this->paidThrough($owingMembership);
        $this->send($this->paymentReport('I-SUB-OWE', 'PAY-OWE', 2000, $owingEmail));
        $this->assertSame(1000, $this->app->make(LedgerReader::class)->view($this->renewals($owing)[0])->owed(), 'The difference stays owed.');
        $this->assertSame($kept, $this->paidThrough($owingMembership), 'A term not paid in full moves nothing.');
        $this->assertSame(2000, $this->stored(Payment::class)->where('reference', LegacySubscriptionPayments::reference($this->plugin, 'PAY-OWE'))->sole()->amount, 'What is received is recorded as it is.');
    }

    public function test_more_than_the_price_is_kept_as_credit(): void
    {
        ['person' => $person, 'email' => $email] = $this->member(2500);

        $this->send($this->paymentReport('I-SUB-MORE', 'PAY-MORE', 3100, $email));

        $payment = $this->stored(Payment::class)->where('reference', LegacySubscriptionPayments::reference($this->plugin, 'PAY-MORE'))->sole();
        $this->assertSame([600, false], [(int) $this->stored(Credit::class)->where('from_payment_id', $payment->id)->sum('amount'), (bool) $this->stored(Credit::class)->where('from_payment_id', $payment->id)->value('awaiting_decision')]);
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($this->renewals($person)[0])->owed());
    }

    public function test_a_receipt_is_sent_where_the_setting_says(): void
    {
        $this->settings->set(LegacySubscriptionSettings::SENDS_RECEIPT, true);
        ['email' => $email] = $this->member();

        $this->send($this->paymentReport('I-SUB-RECEIPT', 'PAY-RECEIPT', 2500, $email));

        $payment = $this->stored(Payment::class)->where('reference', LegacySubscriptionPayments::reference($this->plugin, 'PAY-RECEIPT'))->sole();
        $this->assertSame([LedgerNotices::PAYMENT_RECEIVED], $this->noticesQueued($payment->public_id));
    }

    public function test_a_payment_that_matches_nobody_is_held_whole_in_the_task_list_of_unmatched_payments(): void
    {
        $at = $this->app->make(ClockInterface::class)->now();

        $this->send($this->paymentReport('I-SUB-NOBODY', 'PAY-NOBODY', 2500, 'nobody-'.$this->ids->next()->value.'@example.org', $at));

        $held = $this->stored(HeldPayment::class)->where('payment_reference', 'PAY-NOBODY')->sole();
        $this->assertSame([HeldPaymentReason::MatchesNobody, 2500, self::CURRENCY, 'I-SUB-NOBODY', $at->getTimestamp()], [$held->reason, $held->amount, $held->currency, $held->subscription_reference, $held->received_at->getTimestamp()]);
        $this->assertSame(0, $this->stored(Payment::class)->where('reference', LegacySubscriptionPayments::reference($this->plugin, 'PAY-NOBODY'))->count());
        $this->assertSame(TaskRecordType::HeldPayment, $this->unmatchedItem($held->public_id)?->type, 'It is an item of the treasurer\'s list of unmatched payments.');
        $this->assertNotNull($this->app->make(TaskListDeclarations::class)->find(TaskListKey::PaymentsWithNoMember)?->reader()->find($held->publicId()));
    }

    public function test_a_person_with_no_membership_in_force_is_not_linked_and_the_payment_is_held(): void
    {
        $person = $this->people->withSignIn();
        $email = (string) $this->app->make(SignInAddressService::class)->findForPerson($person)?->value;

        // References of this test's own: another test of the run keeps a subscription under the plain ones.
        $tail = bin2hex(random_bytes(4));

        $this->send($this->paymentReport('I-SUB-NONE-'.$tail, 'PAY-NONE-'.$tail, 2500, $email));

        $this->assertSame(HeldPaymentReason::NoMembershipInForce, $this->stored(HeldPayment::class)->where('payment_reference', 'PAY-NONE-'.$tail)->sole()->reason);
        $this->assertSame(0, $this->stored(LegacySubscription::class)->where('provider_reference', 'I-SUB-NONE-'.$tail)->count());
    }

    public function test_a_second_subscription_of_one_membership_is_kept_as_credit_awaiting_a_decision(): void
    {
        ['person' => $person, 'membership' => $membership, 'email' => $email] = $this->member();
        $this->send($this->paymentReport('I-SUB-FIRST', 'PAY-FIRST', 2500, $email));

        $this->send($this->paymentReport('I-SUB-SECOND', 'PAY-SECOND', 2500, $email));

        $second = $this->subscription('I-SUB-SECOND');
        $this->assertSame($membership->id, $second->membership_id);
        $this->assertTrue($this->app->make(LegacySubscriptions::class)->isSecond($second));
        $payment = $this->stored(Payment::class)->where('reference', LegacySubscriptionPayments::reference($this->plugin, 'PAY-SECOND'))->sole();
        $this->assertTrue((bool) $this->stored(Credit::class)->where('from_payment_id', $payment->id)->value('awaiting_decision'), 'A membership has one biller: the second payment waits for the treasurer.');
        $this->assertSame(TaskRecordType::Payment, $this->unmatchedItem($payment->public_id)?->type);
        $this->assertCount(1, $this->renewals($person), 'It pays no term.');
    }

    public function test_a_membership_the_import_source_bills_is_left_with_the_report_in_its_history(): void
    {
        ['person' => $person, 'membership' => $membership, 'email' => $email] = $this->member();
        $this->app->make(MembershipRepository::class)->changeBiller($membership, MembershipBiller::ImportSource);

        $this->send($this->paymentReport('I-SUB-SOURCE', 'PAY-SOURCE', 2500, $email));

        $this->assertSame(1, $this->stored(LegacySubscriptionReport::class)->where('subscription_reference', 'I-SUB-SOURCE')->count());
        $this->assertSame(0, $this->stored(Payment::class)->where('reference', LegacySubscriptionPayments::reference($this->plugin, 'PAY-SOURCE'))->count());
        $this->assertCount(0, $this->renewals($person));
        $this->assertSame([LegacyShadowRowType::PaymentRecorded], array_map(static fn (array $row): LegacyShadowRowType => $row['type'], $this->app->make(LegacyShadowRows::class)->of($this->subscription('I-SUB-SOURCE')->public_id)), 'A shadow row says what it would have recorded.');
    }

    public function test_a_report_of_another_type_is_kept_in_the_history_and_acted_on_by_nobody(): void
    {
        ['person' => $person, 'email' => $email] = $this->member();
        $this->send($this->paymentReport('I-SUB-OTHER', 'PAY-OTHER', 2500, $email));
        $now = $this->app->make(ClockInterface::class)->now();

        $this->send(new SubscriptionReport(SubscriptionReportType::Other, 'I-SUB-OTHER', $now->modify('+1 hour'), providerStatus: 'subscr_modify'));

        $this->assertSame(['paymentReceived', 'other'], array_map(static fn (LegacySubscriptionReport $report): string => $report->type->value, array_values($this->stored(LegacySubscriptionReport::class)->where('subscription_reference', 'I-SUB-OTHER')->orderBy('id')->get()->all())));
        $this->assertSame(LegacySubscriptionStatus::Active, $this->subscription('I-SUB-OTHER')->status());
        $this->assertSame(1, $this->stored(Payment::class)->where('payer_person_id', $person->id)->where('reference', 'like', 'subscription:%')->count());
        $this->assertCount(1, $this->renewals($person));
    }

    public function test_a_payment_is_recorded_whatever_its_time_and_the_amount_last_seen_is_the_newest_reports(): void
    {
        ['membership' => $membership, 'email' => $email] = $this->member();
        $now = $this->app->make(ClockInterface::class)->now();
        $this->send($this->paymentReport('I-SUB-ORDER', 'PAY-ORDER-NEW', 2600, $email, $now));

        $this->send($this->paymentReport('I-SUB-ORDER', 'PAY-ORDER-OLD', 2400, $email, $now->modify('-40 days')));

        $this->assertSame(1, $this->stored(Payment::class)->where('reference', LegacySubscriptionPayments::reference($this->plugin, 'PAY-ORDER-OLD'))->count(), 'An older payment arriving late is recorded.');
        $details = $this->app->make(LegacySubscriptions::class)->getDetails($this->subscription('I-SUB-ORDER'));
        $this->assertSame([2600, 1, $this->app->make(MembershipDays::class)->dayOf($now)], [$details->amount?->amount, $details->intervalMonths, $details->lastPaymentOn], 'What is last seen is the newest report\'s, by the company\'s own time.');
        $this->assertSame($membership->id, $this->subscription('I-SUB-ORDER')->membership_id);
    }
}
