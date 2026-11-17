<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Contracts\Billing\RenewalHold;
use App\Contracts\Memberships\MembershipStandings;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Ledger\RenewalHoldReason;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\InvoiceLine;
use App\Models\Memberships\Membership;
use App\Services\Ledger\LedgerReader;
use App\Services\PaymentReports\RefundedTerms;
use App\Support\Ledger\LineFigures;
use App\Support\Memberships\MembershipFacts;
use Carbon\CarbonImmutable;

/**
 * A membership's renewal held because its last term was given back (docs/design.md PAY-6, PAY-10, R567):
 * a line raised here for the membership that starts the day after its last paid day, and that was refunded
 * whole with the paid-through day moved back ({@see RefundedTerms}), voided whole, or paid and then given
 * back whole by voids and refunds together, after the
 * membership's latest resumption ({@see RenewalResumptions}). The schedule would otherwise invoice and
 * charge that term again at its next run. It is registered once for each of its two reasons, and each
 * asks only its own. A line of an invoice an import brought never holds a renewal. It reads and writes
 * nothing else.
 */
final readonly class ReversedTermHold implements RenewalHold
{
    /**
     * @param  RenewalHoldReason  $holdsFor  Which of its two reasons this one asks: a term refunded, or one voided.
     * @param  MembershipStandings  $standings  The membership's last paid day.
     * @param  LedgerReader  $ledger  Whether a line is void, or was given back whole.
     * @param  RefundedTerms  $refunded  When a line was refunded with the day moved back.
     * @param  RenewalResumptions  $resumptions  When the membership was last resumed.
     *
     * @throws \LogicException For a reason that is not one of its two.
     */
    public function __construct(
        private RenewalHoldReason $holdsFor,
        private MembershipStandings $standings,
        private LedgerReader $ledger,
        private RefundedTerms $refunded,
        private RenewalResumptions $resumptions,
    ) {
        if ($holdsFor !== RenewalHoldReason::TermRefunded && $holdsFor !== RenewalHoldReason::TermVoided) {
            throw new \LogicException('A term given back holds a renewal only as refunded or as voided.');
        }
    }

    /**
     * Why the membership is not renewed by itself: its last term was given back after its latest
     * resumption.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $onDay  The day, `Y-m-d` in the organization's time zone.
     * @return ?string The reason, in words for an admin; null where this hold does not apply.
     */
    #[\Override]
    public function reason(Membership $membership, string $onDay): ?string
    {
        $paidThrough = $this->standings->factsOf([$membership])[$membership->id]->paidThrough();
        if ($paidThrough === null) {
            return null;
        }
        $lines = array_values(InvoiceLine::query()
            ->where('type', InvoiceLineType::MembershipTerm->value)
            ->where('for_record', $membership->public_id)
            ->where('term_starts_on', MembershipFacts::addDays($paidThrough, 1))
            ->where('amount', '>', 0)
            ->whereIn('invoice_id', Invoice::query()->where('brought_by_import', false)->select('id'))
            ->orderBy('id')->get()->all());
        if ($lines === []) {
            return null;
        }
        $keys = array_map(static fn (InvoiceLine $line): int => $line->id, $lines);
        $since = $this->resumptions->latestOf($membership);
        foreach ($this->givenBackAt($keys) as $at) {
            if ($since === null || $at > $since) {
                return $this->holdsFor === RenewalHoldReason::TermRefunded
                    ? 'Renewal is held: its last term was refunded.'
                    : 'Renewal is held: its last term was voided.';
            }
        }

        return null;
    }

    /**
     * When each of the lines was given back in the way this hold asks: refunded with the day moved back;
     * or voided whole, or paid and given back whole by voids and refunds together
     * ({@see LedgerReader::givenBackWhole()}), by the moment of its latest void or refund.
     *
     * @param  list<int>  $keys  The lines' row keys.
     * @return array<int, CarbonImmutable> By the lines' row keys; a line not given back so is left out.
     */
    private function givenBackAt(array $keys): array
    {
        if ($this->holdsFor === RenewalHoldReason::TermRefunded) {
            return $this->refunded->givenBackAt($keys);
        }
        $void = array_keys(array_filter($this->ledger->figures($keys), static fn (LineFigures $figures): bool => $figures->void));
        $at = [];
        foreach (InvoiceAdjustment::query()->whereIn('invoice_line_id', $void)->where('type', LedgerAdjustmentType::Void->value)->orderBy('id')->get() as $adjustment) {
            $at[$adjustment->invoice_line_id] = $adjustment->created_at;
        }
        foreach ($this->ledger->givenBackWhole($keys) as $key => $moment) {
            if (! isset($at[$key]) || $moment > $at[$key]) {
                $at[$key] = $moment;
            }
        }

        return $at;
    }
}
