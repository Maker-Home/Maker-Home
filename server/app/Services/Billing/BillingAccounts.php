<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Contracts\Authorizer;
use App\Contracts\Billing\BilledThing;
use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Pricing\PriceRequest;
use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\RenewalHoldReason;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Payments\PaymentsChargeState;
use App\Http\Resources\Billing\BillingAccountSummary;
use App\Http\Resources\Billing\BillingChargeLine;
use App\Http\Resources\Billing\BillingChargeTax;
use App\Http\Resources\Billing\BillingDueThing;
use App\Http\Resources\Billing\BillingNextCharge;
use App\Http\Resources\Billing\BillingRunEntry;
use App\Http\Resources\Billing\BillingSavedMethodHints;
use App\Http\Resources\Billing\BillingThing;
use App\Http\Resources\Billing\BillingUpcomingRenewal;
use App\Http\Resources\Ledger\LedgerPriceChange;
use App\Http\Resources\Memberships\Money as MoneyResource;
use App\Http\Resources\Reference;
use App\Models\Memberships\Membership;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Services\Payments\PaymentMethods;
use App\Services\Permissions\PersonMentions;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Billing\BillingRunRow;
use App\Support\Billing\ExpectedRenewal;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTax;
use App\Support\Ledger\PriceAdjustment;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\Stubs\RenewalHolds;

/**
 * What the billing schedule answers about accounts, for the operations that read it (PAY-32,
 * PAY-33): one payer's account, the renewals expected between two days, and what each run did.
 * Everything is read from what every source answers of a payer's billed things, so a part's things are in
 * them the day the part registers its source. A payer is named whole in a list only to a caller who may
 * be given their name, and the saved method's hints only to one the permission to view it gives them to.
 * A thing billed and a thing due say whether it renews by invoice and why its renewal is held, and a
 * renewal held is listed on its day and left out of its total, while what falls due is read as the
 * schedule reads it.
 */
final readonly class BillingAccounts
{
    /**
     * @param  BillingSchedule  $schedule  What is billed and what falls due.
     * @param  PriceQuotes  $quotes  Prices the next charge.
     * @param  LedgerReader  $ledger  What is owed and in credit, and the currency.
     * @param  PaymentMethods  $methods  The saved method.
     * @param  MembershipRepository  $memberships  The memberships billed.
     * @param  RenewalsByInvoice  $byInvoice  Which renew by invoice.
     * @param  BillingDays  $billingDays  Each account's billing day.
     * @param  BillingRunRows  $rows  What each run did.
     * @param  Authorizer  $permissions  Whether the caller may see the saved method.
     * @param  PersonMentions  $mentions  Whose mentions the caller is given.
     * @param  MembershipDays  $days  Today.
     * @param  MembershipDueItems  $due  The memberships whose renewal is held.
     * @param  RenewalHolds  $holds  Why a membership is not renewed by itself.
     * @param  CursorPager  $pager  Pages the renewals expected.
     */
    public function __construct(
        private BillingSchedule $schedule,
        private PriceQuotes $quotes,
        private LedgerReader $ledger,
        private PaymentMethods $methods,
        private MembershipRepository $memberships,
        private RenewalsByInvoice $byInvoice,
        private BillingDays $billingDays,
        private BillingRunRows $rows,
        private Authorizer $permissions,
        private PersonMentions $mentions,
        private MembershipDays $days,
        private MembershipDueItems $due,
        private RenewalHolds $holds,
        private CursorPager $pager,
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
        $memberships = $this->membershipsOf($things);
        $balance = $this->ledger->balance($payer);
        $method = $this->methods->savedFor($payer);
        $hints = $method === null || $this->permissions->checkRecord($caller, [Permission::MoneyPaymentMethodView, Permission::MoneyPaymentMethodMineView], $payer) !== true
            ? null
            : new BillingSavedMethodHints($method->type, $method->brand, $method->last_four, $method->expiry_month, $method->expiry_year);

        return new BillingAccountSummary(
            $payer->publicId(),
            $this->billingDayOf($things, $memberships),
            $this->nextCharge($payer, $things, $today),
            MoneyResource::of($balance->owed),
            MoneyResource::of($balance->overdue),
            MoneyResource::of($balance->inCredit),
            $hints,
        );
    }

    /**
     * Each thing billed to a payer as the list of them answers it, by what it is, as the schedule bills it today:
     * whether it renews by invoice and why its renewal is held.
     *
     * @param  Person  $payer  The payer.
     * @return list<BillingThing>
     */
    public function billedThings(Person $payer): array
    {
        $today = $this->days->today();
        $things = $this->schedule->billedThings($payer->public_id, $today);
        $memberships = $this->membershipsOf($things);
        $byInvoice = $this->byInvoice->byInvoiceOf(array_values($memberships));
        $rows = array_map(fn (BilledThing $thing): BillingThing => BillingThing::of(
            $thing,
            in_array($thing->forId, $byInvoice, true),
            isset($memberships[$thing->forId]) && $thing->nextDueDate !== null ? $this->holds->heldFor($memberships[$thing->forId], $today) : [],
        ), $things);
        usort($rows, static fn (BillingThing $one, BillingThing $other): int => [$one->words, $one->forId] <=> [$other->words, $other->forId]);

        return $rows;
    }

    /**
     * The memberships among some billed things, by their public ids.
     *
     * @param  list<BilledThing>  $things  The things.
     * @return array<string, Membership>
     */
    private function membershipsOf(array $things): array
    {
        $memberships = [];
        foreach ($things as $thing) {
            if ($thing->type === InvoiceLineType::MembershipTerm) {
                $membership = $this->memberships->find($thing->forId);
                if ($membership instanceof Membership) {
                    $memberships[$thing->forId] = $membership;
                }
            }
        }

        return $memberships;
    }

    /**
     * One page of the renewals expected on the days from one day to another, both included, the soonest
     * first, at list price: each payer's things that fall due on a day of them, as things stand now, and each
     * membership whose renewal is held on its day, listed with its reasons and left out of the total. A
     * renewal a free month covers is listed, marked, and left out of the total, and the renewals past the
     * free months left are listed on their days. Held whole and paged by the shared pager, and the payers of
     * the page's rows alone are named, each only to a caller who may be given them.
     *
     * @param  string  $from  The first day, `Y-m-d`.
     * @param  string  $until  The last day, `Y-m-d`.
     * @param  PageRequest  $page  The page.
     * @param  Caller  $caller  Who asks.
     * @return Page<BillingUpcomingRenewal>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function upcoming(string $from, string $until, PageRequest $page, Caller $caller): Page|Refusal
    {
        $sliced = $this->pager->slice($this->expectedRenewals($from, $until), $page, static fn (ExpectedRenewal $renewal): string => $renewal->dueOn.':'.$renewal->payerId, boundTo: 'upcomingRenewals:'.$from.':'.$until);
        if ($sliced instanceof Refusal) {
            return $sliced;
        }
        $payers = $this->payersNamed(array_values(array_unique(array_map(static fn (ExpectedRenewal $renewal): string => $renewal->payerId, $sliced->items))), $caller);

        return $sliced->withItems(array_map(static fn (ExpectedRenewal $renewal): BillingUpcomingRenewal => new BillingUpcomingRenewal(
            $renewal->dueOn,
            $payers[$renewal->payerId] ?? null,
            $renewal->things,
            MoneyResource::of($renewal->listTotal),
        ), $sliced->items));
    }

    /**
     * The renewals expected on the days from one day to another, both included, the soonest first, at
     * list price, as {@see upcoming()} lists them, each with its payer's public id and naming nobody: the
     * one reading of them, which the list and the report of renewals expected both give.
     *
     * @param  string  $from  The first day, `Y-m-d`.
     * @param  string  $until  The last day, `Y-m-d`.
     * @return list<ExpectedRenewal>
     */
    public function expectedRenewals(string $from, string $until): array
    {
        /** @var array<string, array<string, array{due: list<DueItem>, held: list<array{item: DueItem, reasons: list<RenewalHoldReason>}>}>> $byPayer What falls due and what is held, by payer and day. */
        $byPayer = [];
        $payerIds = $this->schedule->payersDue($until, MembershipBiller::Here);
        $billed = $this->schedule->billedThingsOf($payerIds, $from);
        /** @var array<string, array<string, true>> $daysOf The days something of each payer falls due on, by the payer's public id. */
        $daysOf = [];
        $pushed = [];
        foreach ($payerIds as $payerId) {
            $daysOf[$payerId] = [];
            foreach ($billed[$payerId] ?? [] as $thing) {
                if ($thing->nextChargeDate !== $thing->nextDueDate) {
                    $pushed[$payerId] = true;
                }
                if ($thing->nextDueDate !== null && $thing->nextDueDate >= $from && $thing->nextDueDate <= $until) {
                    $daysOf[$payerId][$thing->nextDueDate] = true;
                }
            }
        }
        $termsPast = $this->due->termsPastFreeMonthsOf(array_map(strval(...), array_keys($pushed)), $until);
        /** @var array<string, list<DueItem>> $pastFreeMonths The terms past the free months of each payer whose next charge is pushed, by the payer's public id. */
        $pastFreeMonths = [];
        foreach ($payerIds as $payerId) {
            $pastFreeMonths[$payerId] = ! isset($pushed[$payerId]) ? [] : array_values(array_filter($termsPast[$payerId] ?? [], static fn (DueItem $item): bool => $item->term !== null && $item->term->startsOn >= $from));
            foreach ($pastFreeMonths[$payerId] as $item) {
                if ($item->term !== null && $item->term->startsOn <= $until) {
                    $daysOf[$payerId][$item->term->startsOn] = true;
                }
            }
        }
        $itemsDue = $this->schedule->listItemsDueByPayer(array_filter(array_map(static fn (array $days): array => array_map(strval(...), array_keys($days)), $daysOf), static fn (array $days): bool => $days !== []), MembershipBiller::Here);
        foreach ($payerIds as $payerId) {
            foreach (array_keys($daysOf[$payerId]) as $day) {
                $day = (string) $day;
                $items = [
                    ...array_values(array_filter($itemsDue[$payerId][$day] ?? [], static fn (DueItem $item): bool => $item->term === null || $item->term->startsOn === $day)),
                    ...array_values(array_filter($pastFreeMonths[$payerId], static fn (DueItem $item): bool => $item->term?->startsOn === $day)),
                ];
                if ($items !== []) {
                    $byPayer[$payerId][$day] = ['due' => $items, 'held' => []];
                }
            }
        }
        foreach ($this->due->heldBetween($from, $until) as $held) {
            $byPayer[$held['payer']->public_id][$held['renewsOn']] ??= ['due' => [], 'held' => []];
            $byPayer[$held['payer']->public_id][$held['renewsOn']]['held'][] = ['item' => $held['item'], 'reasons' => $held['reasons']];
        }
        $byInvoice = $this->byInvoiceAmong($byPayer);
        $currency = $this->ledger->currency();
        $renewals = [];
        foreach ($byPayer as $payerId => $days) {
            foreach ($days as $day => $found) {
                $renewals[] = new ExpectedRenewal(
                    (string) $payerId,
                    (string) $day,
                    [
                        ...array_map(static fn (DueItem $item): BillingDueThing => BillingDueThing::of($item, isset($byInvoice[$item->forId]), []), $found['due']),
                        ...array_map(static fn (array $held): BillingDueThing => BillingDueThing::of($held['item'], isset($byInvoice[$held['item']->forId]), $held['reasons']), $found['held']),
                    ],
                    array_reduce($found['due'], static fn (Money $sum, DueItem $item): Money => $item->freeMonthReason === null && $item->amount->currency === $currency ? $sum->plus($item->amount) : $sum, new Money(0, $currency)),
                );
            }
        }
        usort($renewals, static fn (ExpectedRenewal $one, ExpectedRenewal $other): int => $one->dueOn <=> $other->dueOn);

        return $renewals;
    }

    /**
     * One page of what the runs of the days from one day to another did, each payer named only to a caller
     * who may be given them, and each charge with where it stands now.
     *
     * @param  string  $from  The first day, `Y-m-d`.
     * @param  string  $until  The last day, `Y-m-d`.
     * @param  PageRequest  $page  The page.
     * @param  Caller  $caller  Who asks.
     * @return Page<BillingRunEntry>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function runs(string $from, string $until, PageRequest $page, Caller $caller): Page|Refusal
    {
        $found = $this->rows->between($from, $until, $page);
        if ($found instanceof Refusal) {
            return $found;
        }
        $payers = $this->payersNamed(array_values(array_unique(array_map(static fn (BillingRunRow $row): string => $row->payerPersonId, $found->items))), $caller);
        $chargeIds = array_values(array_filter(array_map(static fn (BillingRunRow $row): ?string => $row->chargeId, $found->items)));
        /** @var array<string, PaymentsChargeState> $states */
        $states = [];
        foreach (Charge::query()->whereIn('public_id', $chargeIds)->get(['public_id', 'state']) as $charge) {
            $states[$charge->public_id] = $charge->state;
        }

        return $found->withItems(array_map(static function (BillingRunRow $row) use ($payers, $states): BillingRunEntry {
            return new BillingRunEntry(
                $row->onDay,
                $payers[$row->payerPersonId] ?? null,
                $row->outcome,
                self::idOf($row->invoiceId),
                self::idOf($row->chargeId),
                $row->chargeId === null ? null : ($states[$row->chargeId] ?? null),
                $row->words,
            );
        }, $found->items));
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
            if (isset($memberships[$thing->forId]) && $thing->nextDueDate !== null && ($soonest === null || $thing->nextDueDate < $soonest->nextDueDate)) {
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
            if ($thing->nextDueDate !== null && ($soonest === null || $thing->nextDueDate < $soonest)) {
                $soonest = $thing->nextDueDate;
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
        $tax = array_reduce($priced, static fn (Money $sum, PricedLine $line): Money => $sum->plus($line->tax()), new Money(0, $currency));
        $total = array_reduce($priced, static fn (Money $sum, PricedLine $line): Money => $sum->plus($line->total()), new Money(0, $currency));

        return new BillingNextCharge(
            $dueOn,
            array_map(static fn (PricedLine $line): BillingChargeLine => new BillingChargeLine(
                $line->item->type,
                $line->item->forId,
                $line->item->words,
                MoneyResource::of($line->beforeTax()),
                array_map(static fn (PriceAdjustment $change): LedgerPriceChange => LedgerPriceChange::ofAdjustment($change), $line->adjustments),
                MoneyResource::of($line->tax()),
                array_map(static fn (LineTax $tax): BillingChargeTax => new BillingChargeTax($tax->name, MoneyResource::of($tax->amount)), $line->taxes),
                MoneyResource::of($line->total()),
                $line->item->term?->startsOn,
                $line->item->term?->endsOn,
            ), $priced),
            MoneyResource::of($tax),
            self::taxesByName($priced, $currency),
            MoneyResource::of($total),
        );
    }

    /**
     * The taxes of priced lines by name: each tax once, its amounts on every line added up, in the order the
     * lines first name them. Read from the same taxes each line's tax adds up, so they add up to the charge's.
     *
     * @param  list<PricedLine>  $priced  The lines, in the order they would be invoiced.
     * @param  string  $currency  The ledger's currency.
     * @return list<BillingChargeTax>
     */
    private static function taxesByName(array $priced, string $currency): array
    {
        $amounts = [];
        foreach ($priced as $line) {
            foreach ($line->taxes as $tax) {
                $amounts[$tax->name] = ($amounts[$tax->name] ?? new Money(0, $currency))->plus($tax->amount);
            }
        }
        $taxes = [];
        foreach ($amounts as $name => $amount) {
            $taxes[] = new BillingChargeTax((string) $name, MoneyResource::of($amount));
        }

        return $taxes;
    }

    /**
     * The payers a caller may be given, each named whole, read in one statement: by public id, with
     * anyone the caller may not be given, or who is not on file, left out.
     *
     * @param  list<string>  $payerIds  The payers' public ids.
     * @param  Caller  $caller  Who asks.
     * @return array<string, Reference>
     */
    private function payersNamed(array $payerIds, Caller $caller): array
    {
        if ($payerIds === []) {
            return [];
        }
        $shown = $this->mentions->givenTo($caller);
        $named = [];
        foreach (Person::query()->whereIn('public_id', $payerIds)->get() as $person) {
            if ($shown($person)) {
                $named[$person->public_id] = Reference::of($person);
            }
        }

        return $named;
    }

    /**
     * Of the memberships among the things due and held, those that renew by invoice now, read in a fixed
     * number of statements.
     *
     * @param  array<string, array<string, array{due: list<DueItem>, held: list<array{item: DueItem, reasons: list<RenewalHoldReason>}>}>>  $byPayer  What falls due and what is held, by payer and day.
     * @return array<string, true> The memberships' public ids.
     */
    private function byInvoiceAmong(array $byPayer): array
    {
        $ids = [];
        foreach ($byPayer as $days) {
            foreach ($days as $found) {
                foreach ([...$found['due'], ...array_map(static fn (array $held): DueItem => $held['item'], $found['held'])] as $item) {
                    if ($item->type === InvoiceLineType::MembershipTerm) {
                        $ids[$item->forId] = true;
                    }
                }
            }
        }
        if ($ids === []) {
            return [];
        }
        $memberships = Membership::query()->whereIn('public_id', array_keys($ids))->get()->all();

        return array_fill_keys($this->byInvoice->byInvoiceOf(array_values($memberships)), true);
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
