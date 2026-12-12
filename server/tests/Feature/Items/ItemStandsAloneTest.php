<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\Memberships\MembershipStatuses;
use App\Enums\Items\ItemPriceTerm;
use App\Enums\Items\ItemTakenBy;
use App\Enums\Items\RecurringItemState;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\MembershipStatus;
use App\Jobs\Items\AnnounceItemMoments;
use App\Models\Items\RecurringItem;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Billing\BillingSchedule;
use App\Services\Billing\EndedTerms;
use App\Services\Items\RecurringItemDues;
use App\Services\Items\RecurringItemReader;
use App\Support\ActedBy;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\MembershipDetails;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * An item stands on its own (docs/design.md SVC-4, SVC-5, SVC-6, PAY-29): a recurring item is billed,
 * lapses and ends by its own payments and dates. A tote and a monthly donation, both for members in good
 * standing, go the same way: a membership that lapses, or is canceled and ended, stops neither, so each
 * is raised and paid on its day and stays active; and each left unpaid past its own grace expires while
 * the membership stays in good standing, its line no longer paid, the membership's own lines untouched.
 */
final class ItemStandsAloneTest extends RecurringItemsTestCase
{
    public function test_a_membership_that_lapses_stops_neither_a_tote_nor_a_donation_each_is_raised_paid_and_stays_active(): void
    {
        $member = $this->member();
        [$tote, $donation] = $this->toteAndDonation($member);
        $first = $this->nextDue($tote);
        $this->assertSame($first, $this->nextDue($donation), 'Both are counted from the day they were taken.');
        $this->runBilling($member, $first);
        $second = $this->nextDue($tote);

        $ahead = MembershipDetails::addDays($second, -5);
        $this->travelTo(CarbonImmutable::parse($ahead.' 12:00:00', 'UTC'));
        $this->assertSame(MembershipStatus::Lapsed, $this->app->make(MembershipStatuses::class)->getStatusOnDate($member, $ahead)->status, 'The membership has lapsed before the second day due.');
        $this->announce();
        foreach ([$tote, $donation] as $holding) {
            $this->assertSame(0, $this->hooksOfHolding('recurringItem.expiring', $holding->public_id), 'A holding that will renew is not told it is expiring.');
        }
        $this->travelTo(CarbonImmutable::parse($second.' 12:00:00', 'UTC'));
        $due = $this->app->make(RecurringItemDues::class)->itemsDue($member->public_id, $second, MembershipBiller::Here);
        $this->assertEqualsCanonicalizing([$tote->public_id, $donation->public_id], array_map(static fn (DueItem $item): string => $item->forId, $due));
        $this->assertNoLineEnded($member, $due, $second);

        $this->runBilling($member, $second);

        foreach ([$tote, $donation] as $holding) {
            $view = $this->app->make(RecurringItemReader::class)->view($holding);
            $this->assertGreaterThan($second, (string) $view->details->paidThrough, 'Its next term is paid.');
            $this->assertSame(RecurringItemState::Active, $view->stateOn($second));
        }
    }

    public function test_a_membership_canceled_and_ended_leaves_a_tote_and_a_donation_renewing(): void
    {
        $member = $this->member();
        [$tote, $donation] = $this->toteAndDonation($member);
        $membership = $this->stored(Membership::class)->where('person_id', $member->id)->sole();
        $this->assertInstanceOf(Membership::class, $membership);
        $memberships = $this->app->make(MembershipRepository::class);
        $this->assertNotInstanceOf(Refusal::class, $memberships->cancel($membership, ActedBy::person($member)));
        $this->assertNotInstanceOf(Refusal::class, $memberships->end($membership, $this->fixture->day(0), 'Moved away.', ActedBy::person($this->people->person())));
        $next = $this->nextDue($tote);

        $this->travelTo(CarbonImmutable::parse($next.' 12:00:00', 'UTC'));
        $this->assertSame(MembershipStatus::Ended, $this->app->make(MembershipStatuses::class)->getStatusOnDate($member, $next)->status);
        $this->runBilling($member, $next);

        foreach ([$tote, $donation] as $holding) {
            $view = $this->app->make(RecurringItemReader::class)->view($holding);
            $this->assertGreaterThanOrEqual($next, (string) $view->details->paidThrough, 'Its next term is paid.');
            $this->assertSame(RecurringItemState::Active, $view->stateOn($next));
        }
    }

    public function test_a_tote_and_a_donation_unpaid_past_their_own_grace_expire_while_the_membership_stays_in_good_standing(): void
    {
        $admin = $this->people->person();
        $member = $this->stored(Person::class)->whereKey($this->fixture->assigned($admin)->person_id)->sole();
        $this->assertInstanceOf(Person::class, $member);
        $this->savedFake($member, $this->plugin);
        [$tote, $donation] = $this->toteAndDonation($member);
        $next = $this->nextDue($tote);
        $due = $this->app->make(RecurringItemDues::class)->itemsDue($member->public_id, $next, MembershipBiller::Here);
        $this->assertCount(2, $due);
        $invoice = $this->ledger()->raise(new NewInvoice($member, LedgerInvoiceType::Renewal, array_map(static fn (DueItem $item): PricedLine => new PricedLine($item), $due), $next));
        $this->assertInstanceOf(Invoice::class, $invoice);
        $ended = $this->app->make(EndedTerms::class);
        foreach ($this->linesOf($invoice) as $line) {
            $this->assertFalse($ended->hasEnded($line), 'A line of a holding in grace is still paid.');
        }

        $grace = $this->app->make(RecurringItemReader::class)->view($tote)->details->graceDays;
        $after = MembershipDetails::addDays($next, $grace + 1);
        $this->travelTo(CarbonImmutable::parse($after.' 12:00:00', 'UTC'));

        $this->assertSame(MembershipStatus::Good, $this->app->make(MembershipStatuses::class)->getStatusOnDate($member, $after)->status);
        foreach ([$tote, $donation] as $holding) {
            $this->assertSame(RecurringItemState::Expired, $this->app->make(RecurringItemReader::class)->view($holding)->stateOn($after));
        }
        $this->assertSame([], $this->app->make(RecurringItemDues::class)->itemsDue($member->public_id, $after, MembershipBiller::Here), 'An expired holding is raised no more.');
        foreach ($this->linesOf($invoice) as $line) {
            $this->assertTrue($ended->hasEnded($line), 'A line of an expired holding is no longer paid.');
        }
        $this->announce();
        $this->assertSame(1, $this->hooksOfHolding('recurringItem.expired', $tote->public_id));
        $this->assertSame(1, $this->hooksOfHolding('recurringItem.expired', $donation->public_id));
    }

    /**
     * A monthly tote and a monthly donation, both for members in good standing, taken and paid by a member.
     *
     * @param  Person  $member  The member, in good standing, with a saved method.
     * @return array{0: RecurringItem, 1: RecurringItem}
     */
    private function toteAndDonation(Person $member): array
    {
        $tote = $this->holdings->taken($member, $this->items->term($this->items->item(monthly: 3000, numbered: false), ItemPriceTerm::Monthly))->holding;
        $donation = $this->holdings->taken($member, $this->items->term($this->items->donation(monthly: 500, takenBy: ItemTakenBy::MembersInGoodStanding), ItemPriceTerm::Monthly))->holding;
        $this->work();
        $this->assertNotNull($tote);
        $this->assertNotNull($donation);

        return [$tote, $donation];
    }

    /**
     * The next day a holding falls due.
     *
     * @param  RecurringItem  $holding  The holding.
     */
    private function nextDue(RecurringItem $holding): string
    {
        $next = $this->app->make(RecurringItemReader::class)->view($holding)->details->nextDueOn();
        $this->assertNotNull($next);

        return $next;
    }

    /**
     * Run a payer's billing on a day, at noon of that day, as the schedule does, and the charges it orders.
     *
     * @param  Person  $payer  The payer.
     * @param  string  $day  The day, `Y-m-d`.
     */
    private function runBilling(Person $payer, string $day): void
    {
        $this->travelTo(CarbonImmutable::parse($day.' 12:00:00', 'UTC'));
        $run = $this->actors->actingAs(FakeActorContext::job('queuedJob:billing'), fn (): mixed => $this->app->make(BillingSchedule::class)->run($payer, $day));
        $this->assertNotInstanceOf(Refusal::class, $run);
        $this->work();
    }

    /**
     * Raise what is due on a day on an invoice, inside a transaction rolled back, and hold that no line of
     * it has ended.
     *
     * @param  Person  $payer  The payer.
     * @param  list<DueItem>  $due  What is due.
     * @param  string  $day  The day, `Y-m-d`.
     */
    private function assertNoLineEnded(Person $payer, array $due, string $day): void
    {
        DB::beginTransaction();
        try {
            $invoice = $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceType::Renewal, array_map(static fn (DueItem $item): PricedLine => new PricedLine($item), $due), $day));
            $this->assertInstanceOf(Invoice::class, $invoice);
            $ended = $this->app->make(EndedTerms::class);
            foreach ($this->linesOf($invoice) as $line) {
                $this->assertInstanceOf(InvoiceLine::class, $line);
                $this->assertFalse($ended->hasEnded($line), 'A line of an active holding is paid whatever the membership\'s standing.');
            }
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Run the daily job of items' moments, as the scheduler does.
     */
    private function announce(): void
    {
        $this->actors->actingAs(FakeActorContext::job('scheduledJob:announceItemMoments'), fn (): mixed => $this->app->call([new AnnounceItemMoments, 'handle']));
    }
}
