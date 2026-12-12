<?php

declare(strict_types=1);

namespace Tests\Feature\Referrals;

use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Jobs\Referrals\SendReferralRewardNotice;
use App\Jobs\Referrals\SettleReferrals;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Models\Referrals\Referral;
use App\Services\Memberships\FreeMonthService;
use App\Services\Pricing\DiscountCodeRule;
use App\Services\Referrals\ReferralSettling;
use App\Services\Referrals\ReferralStatusService;
use App\Support\ActedBy;
use App\Support\Billing\BillingDay;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\PriceAdjustment;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\MembershipDetails;
use App\Support\Referrals\ReferralStatusView;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Feature\Ledger\LedgerTestCase;
use Tests\Support\FakeActorContext;

/**
 * The base of the tests of settling referrals (docs/design.md REF-3, REF-4): the ledger's base, with the clock
 * stopped where the test begins, and the steps of a referral's history as a test writes them: a member who
 * refers, a referral of a new person with a membership of their own, its term lines raised and paid, and a run
 * of the daily job as the system.
 */
abstract class ReferralSettlingTestCase extends LedgerTestCase
{
    /** The price of each term line, in minor units. */
    protected const int PRICE = 2500;

    #[\Override]
    protected function setUp(): void
    {
        $this->travelTo(CarbonImmutable::now());
        parent::setUp();
    }

    /**
     * A member in good standing, who holds a monthly membership that renews.
     */
    protected function referrer(): Person
    {
        return $this->holderOf($this->fixture->inGoodStanding());
    }

    /**
     * A referral by a member of a new person, written as placing writes one, of the membership given or of a
     * new one in good standing.
     *
     * @param  Person  $referrer  The member.
     * @param  ?Membership  $membership  The referred person's membership; a new one when null.
     */
    protected function referralOf(Person $referrer, ?Membership $membership = null): Referral
    {
        $membership ??= $this->fixture->inGoodStanding();
        $referral = new Referral(['referrer_person_id' => $referrer->id, 'referred_person_id' => $membership->person_id, 'membership_id' => $membership->id, 'code' => 'RF'.strtoupper(bin2hex(random_bytes(3)))]);
        DB::transaction(static fn (): bool => $referral->save());

        return $referral;
    }

    /**
     * Monthly term lines of a referral's membership, one invoice each, from the first day given, each paid
     * where asked: true for paid, false for owed, `free` for one a free month took the whole price of.
     *
     * @param  Referral  $referral  The referral.
     * @param  list<bool|string>  $terms  Each term in turn.
     * @param  ?string  $from  The first term's first day, `Y-m-d`; forty days ago when null.
     * @return list<array{invoice: Invoice, line: InvoiceLine, payment: ?Payment}>
     */
    protected function monthlyTerms(Referral $referral, array $terms, ?string $from = null): array
    {
        $from ??= $this->fixture->day(-40);
        $day = new BillingDay($from);
        $made = [];
        foreach ($terms as $place => $paid) {
            $made[] = $this->term($referral, $day->monthsAfter($from, $place), MembershipDetails::addDays($day->monthsAfter($from, $place + 1), -1), $paid);
        }

        return $made;
    }

    /**
     * One term line of a referral's membership, on an invoice of its own, paid where asked.
     *
     * @param  Referral  $referral  The referral.
     * @param  string  $startsOn  Its first day, `Y-m-d`.
     * @param  string  $endsOn  Its last day, `Y-m-d`.
     * @param  bool|string  $paid  True for paid, false for owed, or one that charges nothing: `free` for one a free
     *                             month took the whole price of, `discount` for one a discount code took the whole
     *                             price of, `nothingPriced` for one of a plan priced at nothing, `waived` for one
     *                             whose whole price was waived.
     * @return array{invoice: Invoice, line: InvoiceLine, payment: ?Payment}
     */
    protected function term(Referral $referral, string $startsOn, string $endsOn, bool|string $paid = true): array
    {
        $membership = $this->stored(Membership::class)->whereKey($referral->membership_id)->sole();
        $payer = $this->stored(Person::class)->whereKey($membership->payer_person_id)->sole();
        $adjustments = match ($paid) {
            'free' => [new PriceAdjustment($this->ledgerRows->money(-self::PRICE), 'Free month: Referral reward', FreeMonthService::RULE)],
            'discount' => [new PriceAdjustment($this->ledgerRows->money(-self::PRICE), 'A code for the whole price', DiscountCodeRule::NAME)],
            default => [],
        };
        $invoice = $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceType::Renewal, [
            new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, $membership->public_id, 'A term', $this->ledgerRows->money($paid === 'nothingPriced' ? 0 : self::PRICE), new LineTerm($startsOn, $endsOn)), $adjustments),
        ], $startsOn));
        $this->assertInstanceOf(Invoice::class, $invoice);
        $line = $this->linesOf($invoice)[0];
        if ($paid === 'waived') {
            $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($invoice, $line, LedgerAdjustmentType::Waive, self::PRICE, 'Waived whole.', ActedBy::system()));
        }

        return ['invoice' => $invoice, 'line' => $line, 'payment' => $paid === true ? $this->ledgerRows->pay($invoice) : null];
    }

    /**
     * Pay a term line raised before.
     *
     * @param  array{invoice: Invoice, line: InvoiceLine, payment: ?Payment}  $term  The term.
     */
    protected function pay(array $term): Payment
    {
        return $this->ledgerRows->pay($term['invoice']);
    }

    /**
     * Run the daily job, as the schedule runs it: as the system. The person acting for the fixtures is put back after.
     */
    protected function settle(): void
    {
        $this->actors->forget();
        (new SettleReferrals)->handle($this->app->make(ReferralSettling::class), $this->app->make(LoggerInterface::class), $this->actors);
        $this->actors->actAs(FakeActorContext::person());
    }

    /**
     * Where a referral stands now, read afresh.
     *
     * @param  Referral  $referral  The referral.
     */
    protected function getStatus(Referral $referral): ReferralStatusView
    {
        $stored = $this->fresh($referral);

        return $this->app->make(ReferralStatusService::class)->of([$stored])[$stored->id];
    }

    /**
     * A referral as it is stored now.
     *
     * @param  Referral  $referral  The referral.
     */
    protected function fresh(Referral $referral): Referral
    {
        return $this->stored(Referral::class)->whereKey($referral->id)->sole();
    }

    /**
     * The holder of a membership.
     *
     * @param  Membership  $membership  The membership.
     */
    protected function holderOf(Membership $membership): Person
    {
        return $this->stored(Person::class)->whereKey($membership->person_id)->sole();
    }

    /**
     * The membership a person holds alone.
     *
     * @param  Person  $person  The person.
     */
    protected function membershipOf(Person $person): Membership
    {
        return $this->stored(Membership::class)->where('person_id', $person->id)->whereNull('household_id')->orderBy('id')->firstOrFail();
    }

    /**
     * The referrals whose notice of a reward is on the job queue, by their public ids, in the order pushed.
     *
     * @param  Referral  ...$referrals  The referrals.
     * @return list<string>
     */
    protected function noticesOf(Referral ...$referrals): array
    {
        $mine = array_map(static fn (Referral $referral): string => $referral->public_id, $referrals);
        $queued = [];
        foreach (DB::table('jobs')->orderBy('id')->get() as $job) {
            $command = json_decode((string) $job->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $sent = is_string($command) ? unserialize($command, ['allowed_classes' => [SendReferralRewardNotice::class]]) : null;
            if ($sent instanceof SendReferralRewardNotice && in_array($sent->referralId, $mine, true)) {
                $queued[] = $sent->referralId;
            }
        }

        return $queued;
    }
}
