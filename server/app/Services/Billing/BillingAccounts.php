<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Contracts\Billing\BilledThing;
use App\Contracts\Memberships\Memberships;
use App\Contracts\PermissionAnswer;
use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Pricing\PriceRequest;
use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Payments\PaymentsChargeState;
use App\Http\Resources\Billing\BillingAccountSummary;
use App\Http\Resources\Billing\BillingChargeLine;
use App\Http\Resources\Billing\BillingDueThing;
use App\Http\Resources\Billing\BillingNextCharge;
use App\Http\Resources\Billing\BillingRunEntry;
use App\Http\Resources\Billing\BillingSavedMethodHints;
use App\Http\Resources\Billing\BillingThing;
use App\Http\Resources\Billing\BillingUpcomingRenewal;
use App\Http\Resources\Memberships\Money as MoneyAnswer;
use App\Models\Memberships\Membership;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Services\LegacySubscriptions\LegacySubscriptionAnswers;
use App\Services\Memberships\MembershipDays;
use App\Services\Payments\PaymentMethods;
use App\Services\Permissions\HoldingNames;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Billing\BillingRunRow;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\PublicId;
use App\Support\Refusal;

/**
 * What the billing schedule answers about accounts, for the operations that read it (docs/design.md
 * PAY-32, PAY-33): one payer's account, the renewals expected between two days, and what each run did.
 * Everything is read from what every source answers of a payer's billed things, so a part's things are in
 * them the day the part registers its source. A payer is named in a list only to a caller who may be
 * given their name, and the saved method's hints only to one the permission to view it gives them to.
 */
final readonly class BillingAccounts
{
    /**
     * @param  BillingSchedule  $schedule  What is billed and what falls due.
     * @param  PriceQuotes  $quotes  Prices the next charge.
     * @param  LedgerReader  $ledger  What is owed and in credit, and the currency.
     * @param  PaymentMethods  $methods  The saved method.
     * @param  Memberships  $memberships  The memberships billed.
     * @param  RenewalsByInvoice  $byInvoice  Which renew by invoice.
     * @param  BillingDays  $billingDays  Each account's billing day.
     * @param  BillingRunRows  $rows  What each run did.
     * @param  PermissionAnswer  $permissions  Whether the caller may see the saved method.
     * @param  HoldingNames  $names  Whom the caller may be given.
     * @param  MembershipDays  $days  Today.
     * @param  LegacySubscriptionAnswers  $legacySubscriptions  The subscriptions that pay or paid for its memberships.
     */
    public function __construct(
        private BillingSchedule $schedule,
        private PriceQuotes $quotes,
        private LedgerReader $ledger,
        private PaymentMethods $methods,
        private Memberships $memberships,
        private RenewalsByInvoice $byInvoice,
        private BillingDays $billingDays,
        private BillingRunRows $rows,
        private PermissionAnswer $permissions,
        private HoldingNames $names,
        private MembershipDays $days,
        private LegacySubscriptionAnswers $legacySubscriptions,
    ) {}

    /**
     * One payer's account, as a caller may see it.
     *
     * @param  Person  $payer  The payer.
     * @param  Caller  $caller  Who asks.
     */
    public function account(Person $payer, Caller $caller): BillingAccountSummary
    {
        $today = $this->days->today();
        $things = $this->schedule->billedThings($payer->public_id, $today);
        $memberships = [];
        foreach ($things as $thing) {
            if ($thing->type === InvoiceLineType::MembershipTerm) {
                $membership = $this->memberships->find($thing->forId);
                if ($membership instanceof Membership) {
                    $memberships[$thing->forId] = $membership;
                }
            }
        }
        $byInvoice = $this->byInvoice->byInvoiceOf(array_values($memberships));
        $balance = $this->ledger->balance($payer);
        $method = $this->methods->savedFor($payer);
        $hints = $method === null || $this->permissions->forRecord($caller, Permission::MoneyPaymentMethodView, $payer) !== true
            ? null
            : new BillingSavedMethodHints($method->type, $method->brand, $method->last_four, $method->expiry_month, $method->expiry_year);

        return new BillingAccountSummary(
            $payer->publicId(),
            $this->billingDayOf($things, $memberships),
            $this->nextCharge($payer, $things, $today),
            MoneyAnswer::of($balance->owed),
            MoneyAnswer::of($balance->overdue),
            MoneyAnswer::of($balance->inCredit),
            $hints,
            array_map(static fn (BilledThing $thing): BillingThing => BillingThing::of($thing, in_array($thing->forId, $byInvoice, true)), $things),
            $this->legacySubscriptions->forMemberships(array_values(array_map(static fn (Membership $membership): int => $membership->id, $memberships))),
        );
    }

    /**
     * The renewals expected on the days from one day to another, both included, the soonest first, at
     * list price: each payer's things that fall due on a day of them, as things stand now.
     *
     * @param  string  $from  The first day, `Y-m-d`.
     * @param  string  $to  The last day, `Y-m-d`.
     * @param  Caller  $caller  Who asks.
     * @return list<BillingUpcomingRenewal>
     */
    public function upcoming(string $from, string $to, Caller $caller): array
    {
        $shown = $this->names->idsShownTo($caller);
        $currency = $this->ledger->currency();
        $renewals = [];
        foreach ($this->schedule->payersDue($to, MembershipBiller::Here) as $payerId) {
            $byDay = [];
            foreach ($this->schedule->billedThings($payerId, $from) as $thing) {
                if ($thing->nextDueOn !== null && $thing->nextDueOn >= $from && $thing->nextDueOn <= $to) {
                    $byDay[$thing->nextDueOn] = true;
                }
            }
            foreach (array_keys($byDay) as $day) {
                $day = (string) $day;
                $items = array_values(array_filter($this->schedule->itemsDue($payerId, $day, MembershipBiller::Here), static fn (DueItem $item): bool => $item->term === null || $item->term->startsOn === $day));
                if ($items === []) {
                    continue;
                }
                $id = self::idOf($payerId);
                $renewals[] = new BillingUpcomingRenewal(
                    $day,
                    $id !== null && $shown($id) ? $id : null,
                    array_map(static fn (DueItem $item): BillingDueThing => BillingDueThing::of($item), $items),
                    new MoneyAnswer(array_sum(array_map(static fn (DueItem $item): int => $item->amount->amount, $items)), $currency),
                );
            }
        }
        usort($renewals, static fn (BillingUpcomingRenewal $one, BillingUpcomingRenewal $other): int => $one->dueOn <=> $other->dueOn);

        return $renewals;
    }

    /**
     * One page of what the runs of the days from one day to another did, each payer named only to a caller
     * who may be given them, and each charge with where it stands now.
     *
     * @param  string  $from  The first day, `Y-m-d`.
     * @param  string  $to  The last day, `Y-m-d`.
     * @param  PageRequest  $page  The page.
     * @param  Caller  $caller  Who asks.
     * @return Page<BillingRunEntry>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function runs(string $from, string $to, PageRequest $page, Caller $caller): Page|Refusal
    {
        $found = $this->rows->between($from, $to, $page);
        if ($found instanceof Refusal) {
            return $found;
        }
        $shown = $this->names->idsShownTo($caller);
        $chargeIds = array_values(array_filter(array_map(static fn (BillingRunRow $row): ?string => $row->chargeId, $found->items)));
        /** @var array<string, PaymentsChargeState> $states */
        $states = [];
        foreach (Charge::query()->whereIn('public_id', $chargeIds)->get(['public_id', 'state']) as $charge) {
            $states[$charge->public_id] = $charge->state;
        }

        return new Page(array_map(static function (BillingRunRow $row) use ($shown, $states): BillingRunEntry {
            $payer = self::idOf($row->payerPersonId);

            return new BillingRunEntry(
                $row->onDay,
                $payer !== null && $shown($payer) ? $payer : null,
                $row->outcome,
                self::idOf($row->invoiceId),
                self::idOf($row->chargeId),
                $row->chargeId === null ? null : ($states[$row->chargeId] ?? null),
                $row->words,
            );
        }, $found->items), $found->nextCursor);
    }

    /**
     * The day the billing day of the soonest renewing membership is counted from; null for none.
     *
     * @param  list<BilledThing>  $things  The payer's things.
     * @param  array<string, Membership>  $memberships  The memberships among them, by public id.
     */
    private function billingDayOf(array $things, array $memberships): ?string
    {
        $soonest = null;
        foreach ($things as $thing) {
            if (isset($memberships[$thing->forId]) && $thing->nextDueOn !== null && ($soonest === null || $thing->nextDueOn < $soonest->nextDueOn)) {
                $soonest = $thing;
            }
        }
        $membership = $soonest === null ? null : $memberships[$soonest->forId];

        return $membership === null ? null : $this->billingDays->forMembership($membership)?->countedFrom;
    }

    /**
     * What falls due next, priced as it would be today; null where nothing will fall due or the price is
     * refused now.
     *
     * @param  Person  $payer  The payer.
     * @param  list<BilledThing>  $things  The payer's things.
     * @param  string  $today  Today, `Y-m-d`.
     */
    private function nextCharge(Person $payer, array $things, string $today): ?BillingNextCharge
    {
        $soonest = null;
        foreach ($things as $thing) {
            if ($thing->nextDueOn !== null && ($soonest === null || $thing->nextDueOn < $soonest)) {
                $soonest = $thing->nextDueOn;
            }
        }
        if ($soonest === null) {
            return null;
        }
        $dueOn = max($soonest, $today);
        $items = $this->schedule->itemsDue($payer->public_id, $dueOn, MembershipBiller::Here);
        if ($items === []) {
            return null;
        }
        $priced = $this->quotes->quote(new PriceRequest($items, $today, $payer->public_id));
        if ($priced instanceof Refusal) {
            return null;
        }
        $currency = $this->ledger->currency();
        $tax = array_sum(array_map(static fn (PricedLine $line): int => $line->tax()->amount, $priced));
        $total = array_sum(array_map(static fn (PricedLine $line): int => $line->total()->amount, $priced));

        return new BillingNextCharge(
            $dueOn,
            array_map(static fn (PricedLine $line): BillingChargeLine => new BillingChargeLine(
                $line->item->type,
                $line->item->forId,
                $line->item->words,
                MoneyAnswer::of($line->beforeTax()),
                MoneyAnswer::of($line->tax()),
                MoneyAnswer::of($line->total()),
                $line->item->term?->startsOn,
                $line->item->term?->endsOn,
            ), $priced),
            MoneyAnswer::of(new Money($tax, $currency)),
            MoneyAnswer::of(new Money($total, $currency)),
        );
    }

    /**
     * A public id as text, read; null for none, or text that is not one.
     *
     * @param  ?string  $text  The text.
     */
    private static function idOf(?string $text): ?PublicId
    {
        $id = $text === null ? null : PublicId::fromText($text);

        return $id instanceof PublicId ? $id : null;
    }
}
