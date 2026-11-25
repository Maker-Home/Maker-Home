<?php

declare(strict_types=1);

namespace Tests\Feature\Joining;

use App\Contracts\Ledger\PaidLineHandler;
use App\Enums\Items\ItemPriceTerm;
use App\Enums\Ledger\InvoiceLineType;
use App\Jobs\Items\SendDonationReceipt;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\Memberships\Membership;
use App\Services\Items\RecurringItemPaidLines;
use App\Services\Ledger\LedgerNotices;
use App\Services\Ledger\PaidLineHandlers;
use Database\Fixtures\ItemFixture;
use Illuminate\Support\Facades\DB;

/**
 * A donation added to a membership's purchase (docs/design.md PAY-18, POR-20, MEM-1): the buyer joins and
 * gives in one payment; the invoice carries the term and the gift, each its own line; the member is made;
 * and, since the payment paid more than a donation, its payer is sent the payment's receipt beside the
 * donation's own.
 */
final class JoinWithDonationTest extends JoiningTestCase
{
    public function test_a_donation_on_a_membership_purchase_is_its_own_line_and_the_payment_and_the_gift_each_send_one_receipt(): void
    {
        foreach ([InvoiceLineType::ItemTerm, InvoiceLineType::Donation] as $type) {
            $this->app->make(PaidLineHandlers::class)->register($type, fn (): PaidLineHandler => $this->app->make(RecurringItemPaidLines::class));
        }
        $items = $this->app->make(ItemFixture::class);
        $gift = $items->term($items->donation(once: null, monthly: null), ItemPriceTerm::Once);
        $body = $this->visitor();
        [$purchaseId, $secret] = $this->joined($this->fixture->plan(), $body);
        $this->callOperationFromRead('PUT', '/api/v1/purchases/'.$purchaseId.'/donation', ['secret' => $secret, 'itemPriceId' => $gift->public_id, 'amount' => ['amount' => 1000, 'currency' => self::CURRENCY]])
            ->assertStatus(200)->assertJsonPath('price.total.amount', 3500);
        $this->signAll($purchaseId, $secret);

        $this->payFor($purchaseId, $secret);

        $person = $this->peopleAt($body['email'])[0];
        $this->assertSame(1, $this->stored(Membership::class)->where('person_id', $person->id)->count(), 'The member is made.');
        $lines = $this->stored(InvoiceLine::class)->where('invoice_id', $this->purchase($purchaseId)->invoice_id)->orderBy('position')->get();
        $this->assertSame([[InvoiceLineType::MembershipTerm, 2500], [InvoiceLineType::Donation, 1000]], array_map(static fn (InvoiceLine $line): array => [$line->type, $line->amount], array_values($lines->all())));
        $payment = $this->stored(Payment::class)->where('payer_person_id', $person->id)->sole();
        $this->assertSame([LedgerNotices::PAYMENT_RECEIVED], array_values(array_filter($this->noticesQueued($payment->public_id), static fn (string $key): bool => $key === LedgerNotices::PAYMENT_RECEIVED)), 'The payment sends its receipt, once.');
        $gifts = DB::table('jobs')->where('payload', 'like', '%'.class_basename(SendDonationReceipt::class).'%')->where('payload', 'like', '%'.(string) $lines[1]?->public_id.'%')->count();
        $this->assertSame(1, $gifts, 'The gift sends its own receipt, once.');
    }
}
