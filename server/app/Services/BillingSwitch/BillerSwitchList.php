<?php

declare(strict_types=1);

namespace App\Services\BillingSwitch;

use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\PermissionAnswer;
use App\Enums\BillingSwitch\BillerSwitchPaidBy;
use App\Enums\BillingSwitch\BillerSwitchSort;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\Standing;
use App\Http\Resources\BillingSwitch\BillerSwitch;
use App\Http\Resources\BillingSwitch\BillerSwitchFirstCharge;
use App\Http\Resources\BillingSwitch\BillerSwitchFirstTerm;
use App\Http\Resources\BillingSwitch\BillerSwitchRefusal;
use App\Http\Resources\BillingSwitch\BillerSwitchSourcePayment;
use App\Http\Resources\BillingSwitch\MembershipSummary;
use App\Http\Resources\Memberships\Money as MoneyAnswer;
use App\Http\Resources\Memberships\PlanSummary;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\Imports\ImportLink;
use App\Models\Ledger\Payment;
use App\Models\Memberships\Membership;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\Billing\BillingDays;
use App\Services\Billing\BillingSchedule;
use App\Services\Billing\MembershipDueItems;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Services\Memberships\MembershipPlans;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\BillingSwitch\BillerSwitchFilter;
use App\Support\BillingSwitch\SwitchFacts;
use App\Support\Memberships\Money;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\Cursor;

/**
 * The list of the move off the import source (docs/design.md MIG-16, MIG-17, R129): a row for each
 * membership the import source bills now, or that a record of the source was ever linked to, with what
 * {@see BillerSwitchReadiness} decides of a switch of it now, what a switch would lead to, read by the
 * code the switch and the billing schedule run ({@see BillingDays::takeOverDays()}, {@see MembershipDueItems}),
 * and what happened since one. A row tells what
 * its payer pays, so a caller is given a row only where they may see the payer's name and money and the
 * holder's name; the rows of anyone else are left out before the list is paged, so its pages and cursors
 * count nobody else. Sorted by the holder's name, or by the last day paid for, each then by the
 * membership. Every row is derived when asked, in a fixed number of statements however many there are,
 * and nothing is written.
 */
final readonly class BillerSwitchList
{
    /** What a membership with no last day paid for sorts as, after every day. */
    private const string NO_DAY = '~';

    /**
     * @param  BillerSwitchReadiness  $readiness  The one decider of a switch, and what it decides from.
     * @param  PermissionAnswer  $permissions  Whose name and money the caller may see.
     * @param  LedgerReader  $ledger  Where each first charge stands.
     * @param  MembershipDays  $days  The day an invoice was raised on, and today.
     * @param  CursorPager  $pager  Seals and opens the cursor.
     * @param  ConnectionResolverInterface  $connections  Reads the renewal lines raised for the memberships. Its default connection is asked at each call.
     * @param  MembershipDueItems  $dueItems  Who pays for a membership.
     * @param  MembershipPlans  $plans  The plan each membership is on now.
     * @param  BillingDays  $billingDays  The billing day a switch of each would write.
     * @param  MembershipStandings  $standings  Each membership's own standing now, which the billing run bills by.
     */
    public function __construct(
        private BillerSwitchReadiness $readiness,
        private PermissionAnswer $permissions,
        private LedgerReader $ledger,
        private MembershipDays $days,
        private CursorPager $pager,
        private ConnectionResolverInterface $connections,
        private MembershipDueItems $dueItems,
        private MembershipPlans $plans,
        private BillingDays $billingDays,
        private MembershipStandings $standings,
    ) {}

    /**
     * One page of the list.
     *
     * @param  BillerSwitchFilter  $filter  What it is kept to, and its order.
     * @param  PageRequest  $page  The page.
     * @param  Caller  $caller  Who asks.
     * @return Page<BillerSwitch>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(BillerSwitchFilter $filter, PageRequest $page, Caller $caller): Page|Refusal
    {
        $after = null;
        if ($page->cursor !== null) {
            $after = self::positionOf($this->pager->open($page->cursor));
            if ($after === null) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave out.']);
            }
        }
        $query = self::listed();
        if ($filter->billedBy !== null) {
            $query->where('billed_by', $filter->billedBy->value);
        }
        $rows = $this->rows(array_values($query->orderBy('id')->get()->all()), $caller);
        $rows = array_values(array_filter($rows, static fn (BillerSwitch $row): bool => ($filter->ready === null || $row->ready === $filter->ready)
            && ($filter->sourceRenewal === null || $row->sourceRenewal === $filter->sourceRenewal)));
        $positioned = array_map(static fn (BillerSwitch $row): array => [self::sortKeyOf($row, $filter->sort), $row->membership->id->value, $row], $rows);
        usort($positioned, static fn (array $one, array $other): int => [$one[0], $one[1]] <=> [$other[0], $other[1]]);
        $whole = count($positioned);
        if ($after !== null) {
            $positioned = array_values(array_filter($positioned, static fn (array $one): bool => [$one[0], $one[1]] > $after));
        }
        $kept = array_slice($positioned, 0, $page->limit);
        $last = $kept === [] ? null : $kept[count($kept) - 1];

        return Page::counted(
            array_map(static fn (array $one): BillerSwitch => $one[2], $kept),
            count($positioned) > $page->limit && $last !== null ? $this->pager->seal(new Cursor(['key' => $last[0], 'id' => $last[1]])) : null,
            $page,
            $whole,
        );
    }

    /**
     * A membership's row as the list gives it to the caller (docs/design.md API-26): what a switch is made from.
     *
     * @param  Membership  $membership  The membership.
     * @param  Caller  $caller  Who asks.
     * @return ?BillerSwitch Null where the list has no row of it, or leaves its row out for the caller.
     */
    public function row(Membership $membership, Caller $caller): ?BillerSwitch
    {
        return self::listed()->whereKey($membership->id)->exists() ? ($this->rows([$membership], $caller)[0] ?? null) : null;
    }

    /**
     * The rows of some memberships, as the caller is given them, in the order given: a membership whose
     * payer or holder the caller may not see is left out.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @param  Caller  $caller  Who asks.
     * @return list<BillerSwitch>
     */
    public function rows(array $memberships, Caller $caller): array
    {
        $facts = $this->readiness->facts($memberships);
        $holders = Person::query()->whereKey(array_values(array_unique(array_map(static fn (Membership $membership): int => $membership->person_id, $memberships))))->get()->keyBy('id')->all();
        $visible = [];
        $kept = [];
        foreach ($facts as $one) {
            $holder = $holders[$one->membership->person_id] ?? null;
            if ($holder === null
                || ! self::holds($visible[$one->payer->id] ??= $this->permissions->visibleClasses($caller, $one->payer->publicId()), [VisibilityClass::Name, VisibilityClass::Money])
                || ! self::holds($visible[$holder->id] ??= $this->permissions->visibleClasses($caller, $holder->publicId()), [VisibilityClass::Name])) {
                continue;
            }
            $kept[] = [$one, $holder];
        }
        $here = array_values(array_filter(array_map(static fn (array $one): SwitchFacts => $one[0], $kept), static fn (SwitchFacts $one): bool => $one->membership->billed_by === MembershipBiller::Here));
        $plans = $this->plans->plansNow(array_map(static fn (array $one): Membership => $one[0]->membership, $kept));
        $firstCharges = $this->firstCharges($here);
        $payments = $this->sourcePayments($here);
        $firstTerms = $this->firstTerms(array_values(array_filter(array_map(static fn (array $one): SwitchFacts => $one[0], $kept), static fn (SwitchFacts $one): bool => $one->membership->billed_by !== MembershipBiller::Here)));

        return array_map(function (array $one) use ($plans, $firstCharges, $payments, $firstTerms): BillerSwitch {
            [$facts, $holder] = $one;
            $membership = $facts->membership;
            $billedHere = $membership->billed_by === MembershipBiller::Here;
            $reasons = $billedHere ? [] : array_map(static fn (Refusal $refusal): BillerSwitchRefusal => new BillerSwitchRefusal($refusal->code, $refusal->message), $this->readiness->refusals($facts, null));
            $plan = $plans[$membership->id] ?? throw new \LogicException('A membership\'s plan is always on file.');

            return new BillerSwitch(
                new MembershipSummary($membership->publicId(), PersonSummary::of($holder), PlanSummary::of($plan)),
                PersonSummary::of($facts->payer),
                $membership->billed_by,
                $facts->paidThrough,
                $facts->source->lastBroughtAt,
                $facts->source->renewal,
                $facts->renewsByInvoice,
                $facts->savedMethod,
                ! $billedHere && $reasons === [],
                $reasons,
                $billedHere ? $membership->biller_since : null,
                $membership->biller_reason,
                $firstCharges[$membership->id] ?? null,
                $firstTerms[$membership->id] ?? null,
                $payments[$membership->id] ?? [],
            );
        }, $kept);
    }

    /**
     * What keeps a membership's row from the caller: the first class they may not see of its payer's name and
     * money, then of its holder's name; null where they are given the row.
     *
     * @param  Caller  $caller  Who asks.
     * @param  Membership  $membership  The membership.
     */
    public function hiddenOfMembership(Caller $caller, Membership $membership): ?VisibilityClass
    {
        $payerSeen = $this->permissions->visibleClasses($caller, $this->dueItems->payerOf($membership)->publicId());
        foreach ([VisibilityClass::Name, VisibilityClass::Money] as $class) {
            if (! self::holds($payerSeen, [$class])) {
                return $class;
            }
        }
        $holder = Person::query()->whereKey($membership->person_id)->firstOrFail();

        return $this->shows($caller, $holder, [VisibilityClass::Name]) ? null : VisibilityClass::Name;
    }

    /**
     * Whether the caller may see some classes of a person's fields.
     *
     * @param  Caller  $caller  Who asks.
     * @param  Person  $person  The person.
     * @param  list<VisibilityClass>  $classes  What the caller must see.
     */
    public function shows(Caller $caller, Person $person, array $classes): bool
    {
        return self::holds($this->permissions->visibleClasses($caller, $person->publicId()), $classes);
    }

    /**
     * Whether some visibility classes the caller may see hold every one asked.
     *
     * @param  list<VisibilityClass>  $visible  What the caller may see of a person.
     * @param  list<VisibilityClass>  $classes  What the caller must see.
     */
    private static function holds(array $visible, array $classes): bool
    {
        return array_diff(array_map(static fn (VisibilityClass $class): string => $class->value, $classes), array_map(static fn (VisibilityClass $class): string => $class->value, $visible)) === [];
    }

    /**
     * The first renewal invoice raised here for each membership billed here, on or after the day it was
     * switched, by the membership's row key.
     *
     * @param  list<SwitchFacts>  $here  The memberships billed here.
     * @return array<int, BillerSwitchFirstCharge>
     */
    private function firstCharges(array $here): array
    {
        if ($here === []) {
            return [];
        }
        $byPublicId = [];
        foreach ($here as $one) {
            $byPublicId[$one->membership->public_id] = $one->membership;
        }
        $first = [];
        foreach ($this->connections->connection()->table('invoice_lines')->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
            ->where('invoice_lines.type', InvoiceLineType::MembershipTerm->value)->whereIn('invoice_lines.for_record', array_keys($byPublicId))
            ->where('invoices.type', LedgerInvoiceType::Renewal->value)->where('invoices.brought_by_import', false)
            ->orderBy('invoices.id')->get(['invoice_lines.for_record', 'invoices.public_id', 'invoices.due_on', 'invoices.raised_at']) as $line) {
            $membership = $byPublicId[(string) $line->for_record];
            if (isset($first[$membership->id]) || $this->days->dayOf(new \DateTimeImmutable((string) $line->raised_at)) < $membership->biller_since) {
                continue;
            }
            $first[$membership->id] = [(string) $line->public_id, (string) $line->due_on];
        }
        $summaries = $this->ledger->invoiceSummaries(array_values(array_map(static fn (array $one): string => $one[0], $first)));
        $answers = [];
        foreach ($first as $membershipId => [$invoiceId, $dueOn]) {
            $summary = $summaries[$invoiceId] ?? null;
            if ($summary !== null) {
                $answers[$membershipId] = new BillerSwitchFirstCharge(self::idOf($invoiceId), $dueOn, $summary->state);
            }
        }

        return $answers;
    }

    /**
     * What a switch of each membership the source bills would lead to now, by its row key: the day its
     * first term here falls due, the billing day {@see BillingDays::takeOver()} would write, whether that
     * term is billed short into step, and how it is paid. A membership whose import recorded no paid span
     * with a last day, which a switch refuses, is left out.
     *
     * @param  list<SwitchFacts>  $elsewhere  The memberships the source bills.
     * @return array<int, BillerSwitchFirstTerm>
     */
    private function firstTerms(array $elsewhere): array
    {
        if ($elsewhere === []) {
            return [];
        }
        $memberships = array_map(static fn (SwitchFacts $one): Membership => $one->membership, $elsewhere);
        $billingDays = $this->billingDays->takeOverDays($memberships);
        $standings = $this->standings->ownStandingsAt($memberships, $this->days->now());
        $today = $this->days->today();
        $answers = [];
        foreach ($elsewhere as $one) {
            $billingDay = $billingDays[$one->membership->id] ?? null;
            if ($billingDay === null || $one->paidThrough === null) {
                continue;
            }
            $dueOn = MembershipDueItems::nextTermStartsOn($one->paidThrough);
            // The run that bills it is today's where the day has passed, and otherwise the one on that day.
            $paidBy = self::paidByOf($one, $standings[$one->membership->id], $dueOn, max($today, $dueOn));
            $answers[$one->membership->id] = new BillerSwitchFirstTerm(
                $dueOn,
                $dueOn <= $today && in_array($paidBy, [BillerSwitchPaidBy::Invoice, BillerSwitchPaidBy::SavedMethod, BillerSwitchPaidBy::NoSavedMethod], true),
                $billingDay->countedFrom,
                ! MembershipDueItems::startsOnBillingDay($billingDay, $dueOn),
                $paidBy,
            );
        }

        return $answers;
    }

    /**
     * How the first term here of a membership the source bills would be paid, in the order the billing
     * schedule decides it ({@see BillingSchedule}): not at all where it would not be renewed, or where its
     * own standing leaves it out of the run, having lapsed ({@see MembershipDueItems::billsInStanding()});
     * by its subscription at a payment company where that holds its renewal; by invoice where it renews by
     * invoice; by the payer's saved method where one can be charged now; and otherwise invoiced with
     * nothing to charge (PAY-8).
     *
     * @param  SwitchFacts  $facts  What a switch of it is decided from.
     * @param  Standing  $standing  Its own standing now.
     * @param  string  $dueOn  The first day of its first term here, `Y-m-d`.
     * @param  string  $onDay  The day of the run that would bill it, `Y-m-d`.
     */
    private static function paidByOf(SwitchFacts $facts, Standing $standing, string $dueOn, string $onDay): BillerSwitchPaidBy
    {
        return match (true) {
            ! MembershipDueItems::renewsAfter($facts->membership, $facts->paidThrough) => BillerSwitchPaidBy::NotRenewed,
            ! MembershipDueItems::billsInStanding($standing, $dueOn, $onDay) => BillerSwitchPaidBy::Lapsed,
            $facts->legacyHeld => BillerSwitchPaidBy::Subscription,
            $facts->renewsByInvoice => BillerSwitchPaidBy::Invoice,
            $facts->savedMethod => BillerSwitchPaidBy::SavedMethod,
            default => BillerSwitchPaidBy::NoSavedMethod,
        };
    }

    /**
     * The payments an import brought from the payer of each membership billed here, received on or after
     * the day it was switched, in the order received, by the membership's row key. The source's record of a
     * payment names its payer and never the membership it paid, so a payment is set on a row only where
     * the payer has no membership the source still bills, which it could have paid instead.
     *
     * @param  list<SwitchFacts>  $here  The memberships billed here.
     * @return array<int, list<BillerSwitchSourcePayment>>
     */
    private function sourcePayments(array $here): array
    {
        if ($here === []) {
            return [];
        }
        $since = min(array_map(static fn (SwitchFacts $one): string => $one->membership->biller_since, $here));
        $payerKeys = array_values(array_unique(array_map(static fn (SwitchFacts $one): int => $one->payer->id, $here)));
        $atSource = $this->payersBilledAtSource($payerKeys);
        $byPayer = [];
        foreach (Payment::query()->where('brought_by_import', true)->whereIn('payer_person_id', array_values(array_diff($payerKeys, $atSource)))
            ->where('received_on', '>=', $since)->orderBy('received_on')->orderBy('id')->get() as $payment) {
            $byPayer[$payment->payer_person_id][] = $payment;
        }
        $answers = [];
        foreach ($here as $one) {
            foreach ($byPayer[$one->payer->id] ?? [] as $payment) {
                if ($payment->received_on >= $one->membership->biller_since) {
                    $answers[$one->membership->id][] = new BillerSwitchSourcePayment($payment->publicId(), $payment->received_on, MoneyAnswer::of(new Money($payment->amount, $payment->currency)));
                }
            }
        }

        return $answers;
    }

    /**
     * Of some payers, those who pay for a membership the import source bills: their own, or their
     * household's.
     *
     * @param  list<int>  $payerKeys  The payers' row keys.
     * @return list<int>
     */
    private function payersBilledAtSource(array $payerKeys): array
    {
        $households = Household::query()->whereIn('payer_person_id', $payerKeys)->pluck('payer_person_id', 'id')->all();
        $found = [];
        foreach (Membership::query()->where('billed_by', MembershipBiller::ImportSource->value)
            ->where(static fn (Builder $either): Builder => $either
                ->where(static fn (Builder $own): Builder => $own->whereNull('household_id')->whereIn('payer_person_id', $payerKeys))
                ->orWhereIn('household_id', array_keys($households)))
            ->get(['id', 'household_id', 'payer_person_id']) as $membership) {
            $found[] = $membership->household_id === null ? $membership->payer_person_id : (int) $households[$membership->household_id];
        }

        return array_values(array_unique($found));
    }

    /**
     * What a row sorts by in an order.
     *
     * @param  BillerSwitch  $row  The row.
     * @param  ?BillerSwitchSort  $sort  The order; null for the member's name.
     */
    private static function sortKeyOf(BillerSwitch $row, ?BillerSwitchSort $sort): string
    {
        return match ($sort) {
            null => mb_strtolower($row->membership->person->name),
            BillerSwitchSort::PaidThrough => $row->paidThrough ?? self::NO_DAY,
        };
    }

    /**
     * Where a cursor stands in the list; null for one this list did not give.
     *
     * @param  ?Cursor  $cursor  The cursor, opened.
     * @return ?array{0: string, 1: string}
     */
    private static function positionOf(?Cursor $cursor): ?array
    {
        $values = $cursor?->toArray() ?? [];
        $key = $values['key'] ?? null;
        $id = $values['id'] ?? null;
        if (! is_string($key) || ! is_string($id)) {
            return null;
        }

        return [$key, $id];
    }

    /**
     * A stored public id as an id.
     *
     * @param  string  $value  The id as stored.
     *
     * @throws \LogicException For a value no record holds, which a stored id never is.
     */
    private static function idOf(string $value): PublicId
    {
        $id = PublicId::fromText($value);

        return $id instanceof PublicId ? $id : throw new \LogicException('A stored public id is always one.');
    }

    /**
     * The memberships the list has a row of: each the import source bills now, or that a record of the source
     * was ever linked to.
     *
     * @return Builder<Membership>
     */
    private static function listed(): Builder
    {
        return Membership::query()->where(static fn (Builder $either): Builder => $either
            ->where('billed_by', MembershipBiller::ImportSource->value)
            ->orWhereIn('id', ImportLink::query()->select('membership_id')->where('type', ImportLinkType::Membership->value)->whereNotNull('membership_id')));
    }
}
