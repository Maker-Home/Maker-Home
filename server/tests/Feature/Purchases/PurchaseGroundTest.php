<?php

declare(strict_types=1);

namespace Tests\Feature\Purchases;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Purchases\PurchaseState;
use App\Jobs\Purchases\PurgePurchaseDetails;
use App\Models\Checkouts\Checkout;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Payment;
use App\Models\Payments\Charge;
use App\Models\Purchases\Purchase;
use App\Models\Purchases\PurchaseLine;
use App\Models\Purchases\PurchaseMade;
use App\Services\Purchases\PurchaseDetailsStore;
use App\Services\Purchases\PurchaseNotices;
use App\Services\Purchases\Purchases;
use App\Support\Purchases\PurchasesSettings;
use App\Support\Refusal;
use Database\Fixtures\PurchaseFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\Support\TableText;

/**
 * The ground every purchase stands on (docs/design.md PAY-2, SEC-13, AUD-1): the last resort when what was
 * paid for cannot be given, the bounds on open purchases, the purge of what was typed, what is never kept
 * of what was typed, and the census of its record tables.
 */
final class PurchaseGroundTest extends PurchasesTestCase
{
    public function test_a_type_that_fails_while_placing_leaves_the_payment_as_a_credit_awaiting_a_decision(): void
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
        $this->assertSame(1800, (int) $this->stored(Credit::class)->where('from_payment_id', $payment->id)->sum('amount'), 'The whole payment is kept as a credit.');
        $this->assertTrue(TableText::anyHolds(['jobs'], $purchase->public_id), 'The buyer is to be told.');
        $this->assertNull($this->app->make(PurchaseDetailsStore::class)->of($purchase));
        $this->read($started)->assertJsonPath('state', 'unfulfilled')->assertJsonPath('agreements', []);

        $this->assertTrue($this->app->make(PurchaseNotices::class)->sendUnfulfilled($purchase->public_id));
        $told = array_values(array_filter($this->notifier->sent, static fn (array $sent): bool => $sent['key'] === PurchaseNotices::UNFULFILLED && $sent['origin'] === PurchaseNotices::UNFULFILLED.'.'.$purchase->public_id));
        $this->assertCount(1, $told, 'The buyer is told once.');
        $this->assertSame(['organization', 'amount'], array_keys($told[0]['target']->parameters), 'The notice carries nothing typed.');
    }

    public function test_a_type_that_cannot_give_it_is_unfulfilled_with_its_reason(): void
    {
        $started = $this->purchases->made([900]);
        $this->type->notGiven = 'The class was removed.';

        $this->pay($started);

        $this->read($started)->assertJsonPath('state', 'unfulfilled')->assertJsonPath('unfulfilledReason', 'The class was removed.');
    }

    public function test_a_fourth_open_purchase_for_one_email_is_over_its_limit_and_a_second_for_one_subject_cancels_the_first(): void
    {
        $email = 'bounded-'.bin2hex(random_bytes(5)).'@example.org';
        $address = '203.0.113.'.random_int(1, 254);
        $first = $this->purchases->open([500], email: $email, address: $address, subjectId: 'subjectA'.bin2hex(random_bytes(4)));
        $this->assertNotInstanceOf(Refusal::class, $first);
        $again = $this->purchases->open([500], email: $email, address: $address, subjectId: $first->view->purchase->subject_reference);
        $this->assertNotInstanceOf(Refusal::class, $again);
        $this->assertSame(PurchaseState::Canceled, $this->app->make(Purchases::class)->stateOf($this->stand($first)), 'A second for the same subject cancels the first.');

        foreach ([1, 2] as $more) {
            $this->assertNotInstanceOf(Refusal::class, $this->purchases->open([500], email: $email, address: $address, subjectId: 'subjectB'.$more.bin2hex(random_bytes(4))));
        }
        $fourth = $this->purchases->open([500], email: $email, address: $address, subjectId: 'subjectC'.bin2hex(random_bytes(4)));

        $this->assertInstanceOf(Refusal::class, $fourth);
        $this->assertSame(RefusalCode::OverLimit, $fourth->code);
    }

    public function test_one_address_holds_at_most_its_number_of_open_purchases(): void
    {
        $this->settings->set(PurchasesSettings::OPEN_PER_ADDRESS, 2);
        $address = '203.0.113.'.random_int(1, 254).'0';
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
