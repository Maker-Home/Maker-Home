<?php

declare(strict_types=1);

namespace Tests\Feature\Purchases;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Purchases\PurchaseState;
use App\Enums\Purchases\PurchaseSubjectType;
use App\Jobs\Purchases\PurgePurchaseDetails;
use App\Models\Checkouts\Checkout;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\Ledger\RefundCredit;
use App\Models\Payments\Charge;
use App\Models\Purchases\Purchase;
use App\Models\Purchases\PurchaseLine;
use App\Models\Purchases\PurchaseMade;
use App\Services\Ledger\LedgerNotices;
use App\Services\Purchases\PurchaseDetailsStore;
use App\Services\Purchases\Purchases;
use App\Support\Purchases\PurchasesSettings;
use App\Support\Purchases\PurchaseSubject;
use App\Support\Purchases\StartedPurchase;
use App\Support\Refusal;
use Database\Fixtures\PurchaseFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\Support\TableText;

/**
 * The ground every purchase stands on (docs/design.md PAY-2, SEC-13, AUD-1): the last resort when what was
 * paid for cannot be given, the bounds on open purchases, which a stranger typing an owner's email cannot
 * use to stop the owner, an IPv6 caller counted by its network, replacing a purchase, the purge of what was
 * typed, what is never kept of what was typed, and the census of its record tables.
 */
final class PurchaseGroundTest extends PurchasesTestCase
{
    public function test_a_type_that_fails_while_placing_keeps_the_payment_as_a_credit_and_refunds_it_at_once(): void
    {
        $started = $this->purchases->made([1800]);
        $this->type->throws = true;

        [$id] = $this->pay($started);

        $purchase = $this->stand($started);
        $this->assertSame(PurchaseState::Unfulfilled, $this->app->make(Purchases::class)->stateOf($purchase));
        $this->assertNotNull($purchase->unfulfilled_reason);
        $this->assertNotNull($purchase->buyer_person_id, 'The buyer is put on record.');
        $this->assertNull($purchase->invoice_id, 'No invoice is raised.');
        $this->assertNull($purchase->completed_at);
        $charge = $this->stored(Charge::class)->where('public_id', $this->checkoutOf($id)->charge_reference)->sole();
        $this->assertSame($purchase->buyer_person_id, $charge->person_id);
        $payment = $this->stored(Payment::class)->where('reference', $charge->public_id)->sole();
        $this->assertSame($purchase->buyer_person_id, $payment->payer_person_id);
        $credit = $this->stored(Credit::class)->where('from_payment_id', $payment->id)->sole();
        $this->assertSame([1800, true, $purchase->unfulfilled_reason], [$credit->amount, $credit->awaiting_decision, $credit->reason], 'The whole payment is kept as a credit awaiting a decision, with the purchase\'s reason.');
        $this->assertSame([LedgerNotices::PAYMENT_UNAPPLIED], $this->noticesQueued($payment->public_id), 'The buyer is told once, and sent no receipt.');
        $this->assertFalse(TableText::anyHolds(['jobs'], $purchase->public_id), 'No notice of the purchase\'s own is pushed.');
        $this->assertNull($this->app->make(PurchaseDetailsStore::class)->of($purchase));
        $this->read($started)->assertJsonPath('state', 'unfulfilled')->assertJsonPath('agreements', []);

        $this->runNotice(LedgerNotices::PAYMENT_UNAPPLIED, $payment->public_id);
        $told = array_values(array_filter($this->notifier->sent, static fn (array $sent): bool => $sent['key'] === LedgerNotices::PAYMENT_UNAPPLIED));
        $this->assertCount(1, $told, 'The buyer is told once.');
        $this->assertSame(LedgerNotices::PAYMENT_UNAPPLIED.'.'.$payment->public_id.'.refunding', $told[0]['origin']);
        $this->assertSame([$purchase->unfulfilled_reason, '$18.00 is being refunded to the payment method you used.'], [$told[0]['target']->parameters['reason'], $told[0]['target']->parameters['outcome']]);
        $refund = $this->stored(Refund::class)->where('payment_id', $payment->id)->sole();
        $this->assertSame([1800, null], [(int) $this->stored(RefundCredit::class)->where('refund_id', $refund->id)->where('credit_id', $credit->id)->sum('amount'), $refund->made_by_person_id], 'Refunded at once of the credit, by nobody.');
    }

    public function test_a_type_that_cannot_give_it_is_unfulfilled_with_its_reason(): void
    {
        $started = $this->purchases->made([900]);
        $this->type->notGiven = 'The class was removed.';

        $this->pay($started);

        $this->read($started)->assertJsonPath('state', 'unfulfilled')->assertJsonPath('unfulfilledReason', 'The class was removed.');
    }

    public function test_a_purchase_with_an_owner_s_email_leaves_the_owner_s_open_and_three_such_do_not_refuse_the_owner(): void
    {
        $email = 'owner-'.bin2hex(random_bytes(5)).'@example.org';
        $subject = 'subjectA'.bin2hex(random_bytes(4));
        $owner = $this->purchases->open([500], email: $email, address: '203.0.113.'.random_int(1, 254), subjectId: $subject);
        $this->assertInstanceOf(StartedPurchase::class, $owner);
        $this->startCheckout($owner)->assertStatus(201);

        foreach ([1, 2, 3] as $stranger) {
            $this->assertInstanceOf(StartedPurchase::class, $this->purchases->open([500], email: $email, address: '198.51.100.'.random_int(1, 254), subjectId: $subject), "Stranger {$stranger} holds one.");
        }

        $this->assertSame(PurchaseState::Open, $this->app->make(Purchases::class)->stateOf($this->stand($owner)), 'The owner\'s purchase is not canceled.');
        $this->assertInstanceOf(StartedPurchase::class, $this->purchases->open([500], email: $email, address: '203.0.113.'.random_int(1, 254), subjectId: 'subjectB'.bin2hex(random_bytes(4))), 'Holds with no checkout never refuse the owner.');
    }

    public function test_a_fourth_purchase_for_one_email_is_over_its_limit_once_three_have_begun_a_checkout(): void
    {
        $email = 'bounded-'.bin2hex(random_bytes(5)).'@example.org';
        foreach ([1, 2, 3] as $number) {
            $opened = $this->purchases->open([500], email: $email, address: '203.0.113.'.random_int(1, 254), subjectId: 'subject'.$number.bin2hex(random_bytes(4)));
            $this->assertInstanceOf(StartedPurchase::class, $opened);
            $this->startCheckout($opened)->assertStatus(201);
        }

        $fourth = $this->purchases->open([500], email: $email, address: '203.0.113.'.random_int(1, 254), subjectId: 'subjectC'.bin2hex(random_bytes(4)));

        $this->assertInstanceOf(Refusal::class, $fourth);
        $this->assertSame(RefusalCode::OverLimit, $fourth->code);
    }

    public function test_a_purchase_replaced_is_canceled_one_being_paid_is_refused_and_one_ended_is_left(): void
    {
        $purchases = $this->app->make(Purchases::class);
        $open = $this->purchases->made([500]);
        $paying = $this->purchases->made([500]);
        $this->company->actsWithoutAnswering = ['completeCheckout'];
        $this->pay($paying);
        $ended = $this->purchases->made([500]);
        DB::transaction(fn (): mixed => $purchases->cancel($this->stand($ended)));

        $this->assertNull(DB::transaction(fn (): ?Refusal => $purchases->replace($this->stand($open))));
        $refused = DB::transaction(fn (): ?Refusal => $purchases->replace($this->stand($paying)));
        $this->assertNull(DB::transaction(fn (): ?Refusal => $purchases->replace($this->stand($ended))));

        $this->assertSame(PurchaseState::Canceled, $purchases->stateOf($this->stand($open)));
        $this->assertSame(RefusalCode::PaymentUnderWay, $refused?->code);
        $this->assertSame(PurchaseState::Open, $purchases->stateOf($this->stand($paying)));
        $this->assertSame(PurchaseState::Canceled, $purchases->stateOf($this->stand($ended)));
    }

    public function test_a_buyer_s_open_purchases_of_a_subject_are_listed_and_no_other(): void
    {
        $buyer = $this->people->person();
        $subject = 'subject'.bin2hex(random_bytes(4));
        $first = $this->purchases->open([500], buyer: $buyer, address: '203.0.113.'.random_int(1, 254), subjectId: $subject);
        $second = $this->purchases->open([500], buyer: $buyer, address: '203.0.113.'.random_int(1, 254), subjectId: $subject);
        $this->purchases->open([500], buyer: $buyer, address: '203.0.113.'.random_int(1, 254), subjectId: 'other'.bin2hex(random_bytes(4)));
        $this->purchases->open([500], address: '203.0.113.'.random_int(1, 254), subjectId: $subject);
        $this->assertInstanceOf(StartedPurchase::class, $first);
        $this->assertInstanceOf(StartedPurchase::class, $second);

        $listed = $this->app->make(Purchases::class)->openOfBuyer($buyer, new PurchaseSubject(PurchaseSubjectType::Event, $subject, 'A sample class'));

        $this->assertSame([$first->view->purchase->id, $second->view->purchase->id], array_map(static fn (Purchase $purchase): int => $purchase->id, $listed), 'Both stay open: opening cancels nothing.');
    }

    public function test_two_addresses_of_one_ipv6_network_share_the_bound_of_one_address(): void
    {
        $this->settings->set(PurchasesSettings::OPEN_PER_ADDRESS, 2);
        $network = sprintf('2001:db8:%x:%x', random_int(1, 0xFFFF), random_int(1, 0xFFFF));
        foreach (['::1', '::2'] as $host) {
            $this->assertNotInstanceOf(Refusal::class, $this->purchases->open([500], address: $network.$host, subjectId: 'subject'.bin2hex(random_bytes(4))));
        }

        $third = $this->purchases->open([500], address: $network.':ab::3', subjectId: 'subject'.bin2hex(random_bytes(4)));

        $this->assertInstanceOf(Refusal::class, $third);
        $this->assertSame(RefusalCode::OverLimit, $third->code);
        $this->assertSame($this->app->make(Purchases::class)->addressDigest($network.'::1'), $this->app->make(Purchases::class)->addressDigest(' '.$network.'::9 '));
    }

    public function test_one_address_holds_at_most_its_number_of_open_purchases(): void
    {
        $this->settings->set(PurchasesSettings::OPEN_PER_ADDRESS, 2);
        // An address of a block no other test opens a purchase from: one a test before it left a purchase
        // open at would be over its bound already.
        $address = '192.0.2.40';
        foreach ([1, 2] as $number) {
            $this->assertNotInstanceOf(Refusal::class, $this->purchases->open([500], address: $address, subjectId: 'subject'.$number.bin2hex(random_bytes(4))));
        }

        $third = $this->purchases->open([500], address: $address, subjectId: 'subject3'.bin2hex(random_bytes(4)));

        $this->assertInstanceOf(Refusal::class, $third);
        $this->assertSame(RefusalCode::OverLimit, $third->code);
    }

    public function test_what_was_typed_for_a_purchase_left_behind_is_purged_and_the_purchase_stays(): void
    {
        $left = $this->purchases->made([500]);
        $paying = $this->purchases->made([500]);
        $this->company->actsWithoutAnswering = ['completeCheckout'];
        $this->pay($paying);
        $store = $this->app->make(PurchaseDetailsStore::class);

        $this->travel(PurchaseFixture::SECONDS + 60)->seconds();
        $this->app->call([new PurgePurchaseDetails, 'handle']);
        $this->assertNotNull($store->of($this->stand($left)), 'Kept for the setting\'s time after its end.');

        $this->travel($this->settings->integer(PurchasesSettings::DETAILS_KEPT_SECONDS))->seconds();
        $this->app->call([new PurgePurchaseDetails, 'handle']);

        $this->assertNull($store->of($this->stand($left)), 'Purged once the setting\'s time has passed.');
        $this->assertNotNull($store->of($this->stand($paying)), 'Kept while a charge for it is not settled.');
        $this->assertSame(PurchaseState::Expired, $this->app->make(Purchases::class)->stateOf($this->stand($left)), 'The purchase itself stays, expired.');
    }

    public function test_a_cancel_leaves_what_was_typed_and_the_purge_removes_it_its_time_after(): void
    {
        $canceled = $this->purchases->made([500]);
        $this->callOperationFromRead('POST', '/api/v1/purchases/'.$canceled->view->purchase->public_id.'/cancellation', ['secret' => $canceled->secret])->assertStatus(200)->assertJsonPath('state', 'canceled');
        $store = $this->app->make(PurchaseDetailsStore::class);
        $this->assertNotNull($store->of($this->stand($canceled)), 'A cancel deletes nothing typed.');

        $this->travel($this->settings->integer(PurchasesSettings::DETAILS_KEPT_SECONDS) - 60)->seconds();
        $this->app->call([new PurgePurchaseDetails, 'handle']);
        $this->assertNotNull($store->of($this->stand($canceled)), 'Kept for the setting\'s time after the cancel.');

        $this->travel(120)->seconds();
        $this->app->call([new PurgePurchaseDetails, 'handle']);
        $this->assertNull($store->of($this->stand($canceled)), 'Purged the setting\'s time after the cancel.');
    }

    public function test_the_purge_passes_over_a_purchase_whose_checkout_can_still_be_paid_and_takes_it_afterwards(): void
    {
        $started = $this->purchases->made([500]);
        $this->startCheckout($started)->assertStatus(201);
        $this->callOperationFromRead('POST', '/api/v1/purchases/'.$started->view->purchase->public_id.'/cancellation', ['secret' => $started->secret])->assertStatus(200)->assertJsonPath('state', 'canceled');
        $store = $this->app->make(PurchaseDetailsStore::class);
        $kept = $this->settings->integer(PurchasesSettings::DETAILS_KEPT_SECONDS);

        // Past the setting's time after the cancel, and short of it after the checkout's end, which its
        // plugin did not say, so it runs out with the purchase.
        $this->travel($kept + 60)->seconds();
        $this->app->call([new PurgePurchaseDetails, 'handle']);
        $this->assertNotNull($store->of($this->stand($started)), 'Its checkout could still be paid within the setting\'s time.');

        $this->travel(PurchaseFixture::SECONDS)->seconds();
        $this->app->call([new PurgePurchaseDetails, 'handle']);
        $this->assertNull($store->of($this->stand($started)), 'Purged once the setting\'s time has passed after the checkout\'s end too.');
    }

    public function test_nothing_typed_is_kept_in_the_open_and_the_secret_nowhere(): void
    {
        $email = 'typed-'.bin2hex(random_bytes(6)).'@example.org';
        $started = $this->purchases->made([1400], email: $email);
        $this->pay($started);

        $this->assertTrue(TableText::anyHolds(['contact_points'], $email), 'The email typed is on the record of the person completing it made.');
        $this->assertFalse(TableText::anyHolds(['audit_entries', 'jobs', 'hook_outbox', 'purchases', 'purchase_details', 'checkouts', 'charges'], $email));
        $this->assertFalse(TableText::anyHolds(['audit_entries', 'jobs', 'hook_outbox', 'purchases', 'checkouts'], $started->secret));
        $this->assertFalse(str_contains(implode("\n", array_map(static fn (array $line): string => json_encode($line, JSON_THROW_ON_ERROR), $this->recordedLog()->entries())), $email), 'No log line holds the email typed.');
    }

    public function test_every_purchases_model_declares_every_column_and_no_table_has_a_default_or_an_acting_key(): void
    {
        $models = [Purchase::class, PurchaseLine::class, PurchaseMade::class];
        foreach ($models as $model) {
            $this->assertContains($model, AuditedModelCensus::applicationModels());
        }
        $this->assertSame([], AuditedModelCensus::findings($models));
        foreach (['purchases', 'purchase_lines', 'purchase_made'] as $table) {
            $this->assertContains($table, AuditedModelCensus::recordTables());
        }
        $this->assertSame([], AuditedModelCensus::tableFindings(['purchases', 'purchase_lines', 'purchase_made']));
        $this->assertNotContains('purchase_details', AuditedModelCensus::recordTables());
        $this->assertSame(
            "CHECK (((purpose = 'purchase'::text) = (purchase_id IS NOT NULL)))",
            DB::scalar("select pg_get_constraintdef(oid) from pg_constraint where conname = 'checkouts_purchase_named'"),
        );
        $this->assertSame(0, $this->stored(Checkout::class)->whereNull('person_id')->where('purpose', '<>', 'purchase')->count());
        $this->assertSame(0, $this->stored(PurchaseMade::class)->whereNull('made_reference')->count());
    }
}
