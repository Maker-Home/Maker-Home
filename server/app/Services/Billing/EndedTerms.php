<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Contracts\Memberships\MembershipStandings;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Memberships\Standing;
use App\Enums\Services\ServiceHoldingState;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Memberships\Membership;
use App\Services\Memberships\MembershipDays;
use App\Services\Services\ServiceHoldingReader;

/**
 * The one decider of whether what a line's term is for has ended (docs/design.md PAY-6, PAY-29), so that
 * a term is paid only while it has not: a line of a membership's term that began before today, of a
 * membership whose own standing is lapsed or ended; a line of a service's term, of a holding that has
 * expired or ended. A member who comes back starts a new term that day (PAY-29). No other type of line
 * has ended, and no line of an invoice an import brought has. Every place that takes money for a line
 * asks it: an order of a charge, the worker before it sends, and a payment recorded by hand. It reads
 * everything when asked and writes nothing.
 */
final readonly class EndedTerms
{
    /** The standings of a membership whose term has ended; in every other, good among them, it has not. */
    private const array ENDED = [Standing::Lapsed, Standing::Ended];

    /** The states of a holding whose term has ended. */
    private const array HOLDING_ENDED = [ServiceHoldingState::Expired, ServiceHoldingState::Ended];

    /**
     * @param  MembershipStandings  $standings  A membership's own standing now.
     * @param  ServiceHoldingReader  $holdings  A holding's state today.
     * @param  MembershipDays  $days  Now and today, in the organization's days.
     */
    public function __construct(
        private MembershipStandings $standings,
        private ServiceHoldingReader $holdings,
        private MembershipDays $days,
    ) {}

    /**
     * Whether what a line's term is for has ended, so that the line is not paid.
     *
     * @param  InvoiceLine  $line  The line.
     */
    public function hasEnded(InvoiceLine $line): bool
    {
        if ($line->type !== InvoiceLineType::MembershipTerm && $line->type !== InvoiceLineType::ServiceTerm) {
            return false;
        }
        if (Invoice::query()->whereKey($line->invoice_id)->where('brought_by_import', true)->exists()) {
            return false;
        }
        if ($line->type === InvoiceLineType::ServiceTerm) {
            $holding = $this->holdings->find($line->for_record);

            return $holding !== null && in_array($this->holdings->view($holding)->stateOn($this->days->today()), self::HOLDING_ENDED, true);
        }
        if ($line->term_starts_on === null || $line->term_starts_on >= $this->days->today()) {
            return false;
        }
        $membership = Membership::query()->where('public_id', $line->for_record)->first();
        if ($membership === null) {
            return false;
        }

        return in_array($this->standings->ownStandingsAt([$membership], $this->days->now())[$membership->id] ?? null, self::ENDED, true);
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
