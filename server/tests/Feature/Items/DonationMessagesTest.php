<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\Notifications\Notifier;
use App\Enums\Items\ItemPriceTerm;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerExternalMethod;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Payments\PaymentsChargeState;
use App\Jobs\Items\SendDonationReceipt;
use App\Models\Items\RecurringItem;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\Memberships\Membership;
use App\Models\Notifications\Message;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\Recovery\RecoveryCase;
use App\Services\Billing\BillingSchedule;
use App\Services\Billing\RenewalCases;
use App\Services\Items\DonationReceipts;
use App\Services\Items\RecurringItemReader;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerNotices;
use App\Services\Memberships\MembershipStatusService;
use App\Services\Notifications\CatalogueNotifier;
use App\Support\ActedBy;
use App\Support\Payments\ChargeFollowUps;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\Notifications\RecordingTransport;
use Tests\Support\Notifications\TransportOutbox;

/**
 * What a donation tells, and what its renewal that fails touches (docs/design.md PAY-18, PAY-22, MSG-2): a
 * payment that paid a donation alone sends no receipt of a payment beside the donation's own, and the
 * donation's receipt sent twice through the real notifier is one message; a monthly donation whose renewal
 * is declined opens a case of its own, for the donation, and the giver's membership stands as it stood.
 */
final class DonationMessagesTest extends RecurringItemsTestCase
{
    public function test_a_gift_s_payment_sends_no_receipt_of_its_own_and_its_receipt_sent_twice_is_one_message(): void
    {
        $giver = $this->member();
        $payment = $this->given($giver);
        $line = $this->stored(InvoiceLine::class)->where('type', InvoiceLineType::Donation->value)
            ->whereIn('id', $this->stored(Charge::class)->getConnection()->table('payment_allocations')->where('payment_id', $payment->id)->select('invoice_line_id'))->sole();

        $this->assertSame(1, DB::table('jobs')->where('payload', 'like', '%'.class_basename(SendDonationReceipt::class).'%')->where('payload', 'like', '%'.$line->public_id.'%')->count(), 'The donation\'s receipt is asked for.');
        $this->assertNotContains(LedgerNotices::PAYMENT_RECEIVED, $this->noticesQueued($payment->public_id), 'The donation\'s receipt is its one message.');

        $outbox = new TransportOutbox;
        $this->swap(TransportOutbox::class, $outbox);
        $abilities = ['carriesEmail'];
        $name = $this->folders->place([...RecordingTransport::placedWith($abilities), 'abilities' => $abilities, 'settings' => [], 'webhook' => null, 'listensTo' => []]);
        $this->readFolders();
        $this->enable($name);
        $this->swap(Notifier::class, $this->app->make(CatalogueNotifier::class));
        $this->app->forgetInstance(DonationReceipts::class);
        $job = new SendDonationReceipt($line->public_id, $this->fixture->day(0));
        for ($run = 0; $run < 2; $run++) {
            $this->actors->actingAs(FakeActorContext::job('queuedJob:sendDonationReceipt'), fn (): mixed => $this->app->call([$job, 'handle']));
        }

        $this->assertSame(1, (new Message)->newQuery()->where('person_id', $giver->id)->where('notification_key', DonationReceipts::RECEIVED)->count(), 'Run twice, the receipt is one message.');
    }

    public function test_a_payment_of_part_of_a_donation_sends_its_own_receipt(): void
    {
        $giver = $this->member();
        $invoice = $this->ledgerRows->invoice($giver, [2000], type: InvoiceLineType::Donation, forId: 'SampleDonation'.substr($this->unknownId()->value, 0, 9));

        $payment = $this->app->make(Ledger::class)->recordExternalPayment($invoice, $this->ledgerRows->money(500), LedgerExternalMethod::Cash, $this->ledgerRows->day(0), null, ActedBy::person($this->people->person()));

        $this->assertInstanceOf(Payment::class, $payment);
        $this->assertContains(LedgerNotices::PAYMENT_RECEIVED, $this->noticesQueued($payment->public_id), 'No donation\'s receipt goes for a line paid in part, so the payment sends its own.');
    }

    public function test_a_declined_donation_renewal_opens_its_own_case_and_leaves_the_membership_s_standing_as_it_was(): void
    {
        $giver = $this->member();
        $membership = $this->stored(Membership::class)->where('person_id', $giver->id)->sole();
        $paid = $this->app->make(MembershipRepository::class)->recordPeriod($membership, $this->fixture->day(21), $this->fixture->day(120), MembershipWriter::Payment);
        $this->assertNotInstanceOf(Refusal::class, $paid);
        $this->given($giver);
        $holding = $this->stored(RecurringItem::class)->where('holder_person_id', $giver->id)->sole();
        $next = (string) $this->app->make(RecurringItemReader::class)->view($holding)->details->nextDueOn();
        $this->savedFake($giver, $this->plugin, 'neverWorks');
        $this->travelTo(CarbonImmutable::parse($next.' 12:00:00', 'UTC'));
        $before = $this->getStatus($membership);
        // The test's base keeps the charges' follow-ups to its own; a renewal's opens its cases, as the billing part registers it.
        $this->app->make(ChargeFollowUps::class)->add(PaymentsChargeOrigin::Renewal, function (Charge $charge): void {
            $this->app->make(RenewalCases::class)->told($charge);
        });

        $run = $this->actors->actingAs(FakeActorContext::job('queuedJob:billing'), fn (): mixed => $this->app->make(BillingSchedule::class)->run($giver, $next));
        $this->assertNotInstanceOf(Refusal::class, $run);
        $this->work();

        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $giver->id)->where('state', PaymentsChargeState::Failed->value)->count(), 'The renewal was declined.');
        $cases = $this->stored(RecoveryCase::class)->where('payer_person_id', $giver->id)->get();
        $this->assertSame([[InvoiceLineType::Donation, $holding->public_id]], $cases->map(static fn (RecoveryCase $case): array => [$case->type, $case->for_record])->all(), 'One case, for the donation alone.');
        $this->assertSame([MembershipStatus::Good, MembershipStatus::Good], [$before, $this->getStatus($membership)], 'The membership stands as it stood.');
    }

    /**
     * A monthly donation of 7.00 given by a person with their saved method, through the operation, its
     * charge worked: its payment.
     *
     * @param  Person  $giver  Who gives it.
     */
    private function given(Person $giver): Payment
    {
        [, $as] = $this->signedIn(person: $giver);
        $monthly = $this->items->term($this->items->donation(), ItemPriceTerm::Monthly);
        $headers = [...$as, 'Idempotency-Key' => 'gift-'.$this->unknownId()->value];
        $this->callOperation('POST', '/api/v1/people/'.$giver->public_id.'/recurringItems/take', $this->shownTake($giver->public_id, ['itemPriceId' => $monthly->public_id, 'amount' => 700], $headers), $headers)->assertStatus(202);
        $this->work();

        return $this->stored(Payment::class)->where('payer_person_id', $giver->id)->sole();
    }

    /**
     * A membership's standing now.
     *
     * @param  Membership  $membership  The membership.
     */
    private function getStatus(Membership $membership): MembershipStatus
    {
        return $this->app->make(MembershipStatusService::class)->getMembershipStatusesAt([$membership], CarbonImmutable::now()->toDateTimeImmutable())[$membership->id];
    }
}
