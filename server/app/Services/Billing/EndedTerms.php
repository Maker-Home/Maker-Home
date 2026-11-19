<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Contracts\Memberships\MembershipStandings;
use App\Enums\Items\RecurringItemState;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Memberships\Standing;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Memberships\Membership;
use App\Services\Items\RecurringItemReader;
use App\Services\Items\RecurringItems;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Support\Memberships\MembershipFacts;

/**
 * The one decider of whether what a line's term is for has ended (docs/design.md PAY-6, PAY-29, MEM-9,
 * D269), so that a term is paid only while it has not. A line of a membership's term has ended when its
 * membership's own standing is lapsed or ended and the term began before today; when the membership was
 * canceled and the line is not paid in full, since a canceled membership is charged nothing more; or when
 * the term starts after the last day the membership was ended on; or when it is the first term of a
 * membership never paid for, one an admin assigned to be paid, and the plan's grace has run from the
 * term's first day (MEM-11). A line of a recurring item's term, of the type `itemTerm` or `donation`, has
 * ended when its recurring item has expired or ended, but for the term of a renewal of an expired one, a
 * line of an invoice a renewal raised that begins on the day it was raised (SVC-4); a donation's line
 * that is no recurring item's has not. A member who comes back starts a new term that day (PAY-29). No
 * other type of line has ended, and no line of an invoice an import brought has. Every place that takes
 * money for a line asks it: a checkout as it begins, an order of a charge, the worker before it sends, and
 * a payment recorded by hand.
 *
 * A term ended only by a cancellation comes back if the cancellation is undone before the membership's
 * last day, so what is left of a term is voided ({@see EndedTermVoids}) only once it has ended for good
 * ({@see hasEndedForGood()}). It reads everything when asked and writes nothing.
 */
final readonly class EndedTerms
{
    /** The standings of a membership whose term has ended; in every other, good among them, it has not. */
    private const array ENDED = [Standing::Lapsed, Standing::Ended];

    /** The states of a holding whose term has ended. */
    private const array HOLDING_ENDED = [RecurringItemState::Expired, RecurringItemState::Ended];

    /**
     * @param  MembershipStandings  $standings  A membership's own standing now.
     * @param  RecurringItemReader  $holdings  A holding's state today.
     * @param  MembershipDays  $days  Now and today, in the organization's days.
     * @param  LedgerReader  $ledger  Whether a line is paid in full.
     */
    public function __construct(
        private MembershipStandings $standings,
        private RecurringItemReader $holdings,
        private MembershipDays $days,
        private LedgerReader $ledger,
    ) {}

    /**
     * Whether what a line's term is for has ended, so that the line is not paid.
     *
     * @param  InvoiceLine  $line  The line.
     */
    public function hasEnded(InvoiceLine $line): bool
    {
        return $this->ended($line, forGood: false);
    }

    /**
     * Whether what a line's term is for has ended and cannot come back, so that what is left of it is
     * voided (D269): as {@see hasEnded()}, but a line of a canceled membership only once the membership's
     * own standing is lapsed or ended, since the cancellation can be undone until then.
     *
     * @param  InvoiceLine  $line  The line.
     */
    public function hasEndedForGood(InvoiceLine $line): bool
    {
        return $this->ended($line, forGood: true);
    }

    /**
     * Whether what a line's term is for has ended, by the rules of the class.
     *
     * @param  InvoiceLine  $line  The line.
     * @param  bool  $forGood  Whether a cancellation that can still be undone is left out.
     */
    private function ended(InvoiceLine $line, bool $forGood): bool
    {
        if (! in_array($line->type, [InvoiceLineType::MembershipTerm, InvoiceLineType::ItemTerm, InvoiceLineType::Donation], true)) {
            return false;
        }
        if (Invoice::query()->whereKey($line->invoice_id)->where('brought_by_import', true)->exists()) {
            return false;
        }
        if (self::isItemLine($line)) {
            return $this->itemLinesEnded([$line])[$line->id];
        }

        return $this->membershipLineEnded($line, $forGood);
    }

    /**
     * Whether what each of some lines' terms is for has ended, as {@see hasEnded()} says of each, read for
     * them all at once where they are lines of recurring items: the invoices an import brought in one
     * statement, and the recurring items in a fixed number, however many lines there are. A line of a
     * membership's term is asked as {@see hasEnded()} asks it.
     *
     * @param  list<InvoiceLine>  $lines  The lines.
     * @return array<int, bool> By each line's row key.
     */
    public function endedAmong(array $lines): array
    {
        $ended = [];
        $asked = [];
        foreach ($lines as $line) {
            $ended[$line->id] = false;
            if (in_array($line->type, [InvoiceLineType::MembershipTerm, InvoiceLineType::ItemTerm, InvoiceLineType::Donation], true)) {
                $asked[] = $line;
            }
        }
        if ($asked === []) {
            return $ended;
        }
        $imported = array_flip(array_map(intval(...), Invoice::query()->whereIn('id', array_values(array_unique(array_map(static fn (InvoiceLine $line): int => $line->invoice_id, $asked))))->where('brought_by_import', true)->pluck('id')->all()));
        $itemLines = [];
        foreach ($asked as $line) {
            if (isset($imported[$line->invoice_id])) {
                continue;
            }
            if (self::isItemLine($line)) {
                $itemLines[] = $line;
            } else {
                $ended[$line->id] = $this->membershipLineEnded($line, forGood: false);
            }
        }

        return array_replace($ended, $this->itemLinesEnded($itemLines));
    }

    /**
     * Whether a line is of a recurring item's term, of the type `itemTerm` or `donation`.
     *
     * @param  InvoiceLine  $line  The line.
     */
    private static function isItemLine(InvoiceLine $line): bool
    {
        return $line->type === InvoiceLineType::ItemTerm || $line->type === InvoiceLineType::Donation;
    }

    /**
     * Whether each of some lines of recurring items' terms has ended: its recurring item has expired or
     * ended today, by its own state and nothing of a membership (SVC-5); a line that is no recurring
     * item's has not. Read in a fixed number of statements.
     *
     * @param  list<InvoiceLine>  $lines  The lines, each of the type `itemTerm` or `donation`.
     * @return array<int, bool> By each line's row key.
     */
    private function itemLinesEnded(array $lines): array
    {
        if ($lines === []) {
            return [];
        }
        $holdings = $this->holdings->findMany(array_values(array_unique(array_map(static fn (InvoiceLine $line): string => $line->for_record, $lines))));
        $stateOf = [];
        $today = $this->days->today();
        foreach ($this->holdings->views(array_values($holdings)) as $view) {
            $stateOf[$view->holding->public_id] = $view->stateOn($today);
        }
        $renewals = $this->renewalLines($lines, $stateOf);
        $ended = [];
        foreach ($lines as $line) {
            $state = $stateOf[$line->for_record] ?? null;
            $ended[$line->id] = $state !== null && in_array($state, self::HOLDING_ENDED, true) && ! isset($renewals[$line->id]);
        }

        return $ended;
    }

    /**
     * The lines of expired holdings that are the terms of a renewal, which brings a holding back (SVC-4):
     * told by where they came from, an invoice whose origin key is a renewal's, and only where the line
     * begins on the day its invoice was raised; never by their dates alone.
     *
     * @param  list<InvoiceLine>  $lines  The lines of recurring items' terms.
     * @param  array<string, RecurringItemState>  $stateOf  Where each holding stands today, by its public id.
     * @return array<int, true> By the lines' row keys.
     */
    private function renewalLines(array $lines, array $stateOf): array
    {
        $asked = array_values(array_filter($lines, static fn (InvoiceLine $line): bool => ($stateOf[$line->for_record] ?? null) === RecurringItemState::Expired && $line->term_starts_on !== null));
        if ($asked === []) {
            return [];
        }
        /** @var array<int, Invoice> $invoices */
        $invoices = Invoice::query()->whereIn('id', array_values(array_unique(array_map(static fn (InvoiceLine $line): int => $line->invoice_id, $asked))))
            ->where('origin_key', 'like', RecurringItems::RENEWAL_ORIGIN_KEY_PREFIX.'%')->get()->keyBy('id')->all();
        $renewals = [];
        foreach ($asked as $line) {
            $invoice = $invoices[$line->invoice_id] ?? null;
            if ($invoice !== null && $this->days->dayOf($invoice->raised_at) === $line->term_starts_on) {
                $renewals[$line->id] = true;
            }
        }

        return $renewals;
    }

    /**
     * Whether what a line of a membership's term is for has ended, by the rules of the class.
     *
     * @param  InvoiceLine  $line  The line, of the type `membershipTerm`, of an invoice no import brought.
     * @param  bool  $forGood  Whether a cancellation that can still be undone is left out.
     */
    private function membershipLineEnded(InvoiceLine $line, bool $forGood): bool
    {
        $membership = Membership::query()->where('public_id', $line->for_record)->first();
        if ($membership === null) {
            return false;
        }
        if ($line->term_starts_on !== null && $membership->ends_on !== null && $line->term_starts_on > $membership->ends_on) {
            return true;
        }
        $standingEnded = fn (): bool => in_array($this->standings->ownStandingsAt([$membership], $this->days->now())[$membership->id] ?? null, self::ENDED, true);
        if ($membership->canceled_at !== null && ! ($this->ledger->figures([$line->id])[$line->id] ?? null)?->paidInFull && (! $forGood || $standingEnded())) {
            return true;
        }
        if ($line->term_starts_on === null || $line->term_starts_on >= $this->days->today()) {
            return false;
        }

        return $standingEnded() || $this->firstTermRunOut($membership, $line->term_starts_on);
    }

    /**
     * Whether a membership that was never paid for has its first term run out unpaid (MEM-11, R639): it
     * is pending with no span, and the plan's grace, as it holds today, has run from the term's first day.
     * The membership itself stays pending, since standing lapses only from a paid-through day (MEM-6).
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $termStartsOn  The first day of the line's term, `Y-m-d`.
     */
    private function firstTermRunOut(Membership $membership, string $termStartsOn): bool
    {
        $facts = $this->standings->factsOf([$membership])[$membership->id];
        $today = $this->days->today();
        if ($facts->spans !== [] || $facts->standingOn($today, false) !== Standing::Pending) {
            return false;
        }

        return $today > MembershipFacts::addDays($termStartsOn, $facts->grace->on($today));
    }

    /**
     * The first of some lines whose term has ended; null where none has.
     *
     * @param  list<InvoiceLine>  $lines  The lines.
     */
    public function firstEnded(array $lines): ?InvoiceLine
    {
        foreach ($lines as $line) {
            if ($this->hasEnded($line)) {
                return $line;
            }
        }

        return null;
    }
}
