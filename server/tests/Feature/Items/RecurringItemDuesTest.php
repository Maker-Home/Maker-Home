<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Contracts\Billing\BilledThing;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\PlanTerm;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Billing\BillingDays;
use App\Services\Items\RecurringItemDues;
use App\Services\Items\RecurringItemReader;
use App\Services\Payments\Charger;
use App\Support\Billing\BillingDay;
use App\Support\Billing\Proration;
use App\Support\Billing\Term;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\MembershipDetails;
use App\Support\Memberships\Money;
use App\Support\Payments\ChargeOrder;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * The holdings as the billing schedule asks them (docs/design.md SVC-3, SVC-5, PAY-33, MIG-14, MIG-28): a
 * tote taken part way through a term is charged for its days up to the next billing day and then falls due
 * on that day for a whole term; a lapsed member's holding is renewed as a member's is (SVC-5); and a holding the store bills is
 * never invoiced here, by the schedule or by the charger, until it is switched.
 */
final class RecurringItemDuesTest extends RecurringItemsTestCase
{
    public function test_a_tote_taken_mid_term_is_charged_for_its_days_and_then_falls_into_step(): void
    {
        $member = $this->people->withSignIn();
        $membership = $this->fixture->inGoodStanding(holder: $member);
        $this->savedFake($member, $this->plugin);
        $countedFrom = $this->fixture->day(-10);
        DB::transaction(fn (): mixed => $this->app->make(BillingDays::class)->begin($membership, $countedFrom));
        $item = $this->items->item(yearly: 30000, monthly: 3000, numbered: false);
        $term = $this->items->term($item, PlanTerm::Monthly);

        $taken = $this->holdings->taken($member, $term);

        $day = new BillingDay($countedFrom);
        $whole = new Term($day, PlanTerm::Monthly, $day->onOrBefore($this->fixture->day(0)));
        $this->assertInstanceOf(Charge::class, $taken->charge);
        $this->assertSame(Proration::partTerm($whole, $this->fixture->day(0), $term->price() ?? new Money(0, 'USD'))->amount->amount, $taken->charge->amount);
        $this->assertLessThan(3000, $taken->charge->amount);
        $this->work();
        $next = MembershipDetails::addDays($whole->lastDay, 1);
        $this->assertTrue($day->isOn($next), 'The paid days end the day before a billing day.');

        $dues = $this->app->make(RecurringItemDues::class);
        $this->assertNotContains($member->public_id, $dues->listPayersDue($this->fixture->day(0), MembershipBiller::Here));
        $this->assertContains($member->public_id, $dues->listPayersDue($next, MembershipBiller::Here));
        $items = $dues->itemsDue($member->public_id, $next, MembershipBiller::Here);
        $this->assertCount(1, $items);
        $this->assertSame([InvoiceLineType::ItemTerm, $taken->holding?->public_id, 3000, $next], [$items[0]->type, $items[0]->forId, $items[0]->amount->amount, $items[0]->term?->startsOn]);
        $this->assertSame((new Term($day, PlanTerm::Monthly, $next))->lastDay, $items[0]->term?->endsOn);
        $things = $dues->billedThings($member->public_id, $this->fixture->day(0));
        $this->assertSame([[$taken->holding?->public_id, 'active', $whole->lastDay, $next]], array_map(static fn (BilledThing $thing): array => [$thing->forId, $thing->state, $thing->paidThrough, $thing->nextDueDate], $things));
    }

    public function test_a_lapsed_member_s_holding_is_renewed_as_a_member_s_is(): void
    {
        $lapsed = $this->stored(Person::class)->whereKey($this->fixture->lapsed()->person_id)->sole();
        $good = $this->member();
        $term = $this->yearly($this->items->item(numbered: false));
        $admin = $this->people->person();
        $lapsedHolding = $this->holdings->given($lapsed, $term, $admin);
        $goodHolding = $this->holdings->given($good, $term, $admin);
        $dues = $this->app->make(RecurringItemDues::class);
        $lapsedDue = (string) $this->app->make(RecurringItemReader::class)->view($lapsedHolding)->details->nextDueOn();
        $goodDue = (string) $this->app->make(RecurringItemReader::class)->view($goodHolding)->details->nextDueOn();

        $this->assertSame($goodDue, $lapsedDue);
        $this->assertContains($lapsed->public_id, $dues->listPayersDue($lapsedDue, MembershipBiller::Here));
        $this->assertContains($good->public_id, $dues->listPayersDue($goodDue, MembershipBiller::Here));
        $this->assertSame([$lapsedHolding->public_id], array_map(static fn (DueItem $item): string => $item->forId, $dues->itemsDue($lapsed->public_id, $lapsedDue, MembershipBiller::Here)));
    }

    public function test_a_holding_billed_elsewhere_is_never_invoiced_here_until_it_is_switched(): void
    {
        $member = $this->member();
        $item = $this->items->item();
        $holding = $this->holdings->brought($member, $this->yearly($item), $this->items->unit($item), 5);
        $due = $this->fixture->day(6);
        $dues = $this->app->make(RecurringItemDues::class);

        $this->assertNotContains($member->public_id, $dues->listPayersDue($due, MembershipBiller::Here));
        $this->assertContains($member->public_id, $dues->listPayersDue($due, MembershipBiller::ImportSource), 'Shadow billing asks what the store would bill.');
        $this->assertSame(0, $this->hooksOfHolding('recurringItem.started', $holding->public_id), 'A holding an import brings is announced to nobody.');
        DB::beginTransaction();
        try {
            $invoice = $this->ledger()->raise(new NewInvoice($member, LedgerInvoiceType::Renewal, [new PricedLine(new DueItem(InvoiceLineType::ItemTerm, $holding->public_id, 'A tote', new Money(6000, self::CURRENCY)))], $this->fixture->day(0)));
            $this->assertNotInstanceOf(Refusal::class, $invoice);
            $refused = $this->app->make(Charger::class)->chargeSavedPaymentMethod(new ChargeOrder($member, $this->linesOf($invoice), PaymentsChargeOrigin::Renewal, 'A tote', false));
        } finally {
            DB::rollBack();
        }
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::InChargeElsewhere, $refused->code);

        $this->writer()->switchToHere($holding);

        $this->assertContains($member->public_id, $dues->listPayersDue($due, MembershipBiller::Here));
        $this->assertNotContains($member->public_id, $dues->listPayersDue($due, MembershipBiller::ImportSource));
    }
}
