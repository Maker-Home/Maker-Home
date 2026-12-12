<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Contracts\Billing\RenewalHold;
use App\Contracts\Memberships\MembershipStatuses;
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
use App\Support\Memberships\MembershipDetails;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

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
     * @param  MembershipStatuses  $statuses  The membership's last paid day.
     * @param  LedgerReader  $ledger  Whether a line is void, or was given back whole.
     * @param  RefundedTerms  $refunded  When a line was refunded with the day moved back.
     * @param  RenewalResumptions  $resumptions  When the membership was last resumed.
     *
     * @throws \LogicException For a reason that is not one of its two.
     */
    public function __construct(
        private RenewalHoldReason $holdsFor,
        private MembershipStatuses $statuses,
        private LedgerReader $ledger,
        private RefundedTerms $refunded,
        private RenewalResumptions $resumptions,
    ) {
        if ($holdsFor !== RenewalHoldReason::TermRefunded && $holdsFor !== RenewalHoldReason::TermVoided) {
            throw new \LogicException('A term given back holds a renewal only as refunded or as voided.');
        }
    }

    /**
     * Why each membership is not renewed by itself: its last term was given back after its latest
     * resumption. Their facts, the lines of the terms after their last paid days, their latest resumptions
     * and when those lines were given back are each read once for them all.
     *
     * @param  list<array{membership: Membership, onDay: string}>  $asked  Each membership and its day, `Y-m-d` in the organization's time zone.
     * @return array<int, string> The reason, in words for an admin, by the position of what was asked; one this hold does not apply to is left out.
     */
    #[\Override]
    public function getReasons(array $asked): array
    {
        $memberships = [];
        foreach ($asked as $one) {
            $memberships[$one['membership']->id] = $one['membership'];
        }
        $details = $this->statuses->getDetailsByMembership(array_values($memberships));
        /** @var array<string, string> $nextTerms The first day of the term after the last paid day, by the membership's public id. */
        $nextTerms = [];
        foreach ($memberships as $membership) {
            $paidThrough = $details[$membership->id]->paidThrough();
            if ($paidThrough !== null) {
                $nextTerms[$membership->public_id] = MembershipDetails::addDays($paidThrough, 1);
            }
        }
        if ($nextTerms === []) {
            return [];
        }
        /** @var array<string, list<int>> $linesOf The lines of each membership's next term raised here, by its public id, in row order. */
        $linesOf = [];
        $lines = InvoiceLine::query()
            ->where('type', InvoiceLineType::MembershipTerm->value)
            ->where(static function (Builder $terms) use ($nextTerms): void {
                foreach ($nextTerms as $forId => $startsOn) {
                    $terms->orWhere(static fn (Builder $term): Builder => $term->where('for_record', $forId)->where('term_starts_on', $startsOn));
                }
            })
            ->where('amount', '>', 0)
            ->whereIn('invoice_id', Invoice::query()->where('brought_by_import', false)->select('id'))
            ->orderBy('id')->get();
        foreach ($lines as $line) {
            $linesOf[$line->for_record][] = $line->id;
        }
        if ($linesOf === []) {
            return [];
        }
        $held = array_values(array_filter($memberships, static fn (Membership $membership): bool => isset($linesOf[$membership->public_id])));
        $since = $this->resumptions->latestAmong($held);
        $givenBack = $this->givenBackAt(array_merge(...array_values($linesOf)));
        $words = $this->holdsFor === RenewalHoldReason::TermRefunded
            ? 'Renewal is held: its last term was refunded.'
            : 'Renewal is held: its last term was voided.';
        $reasons = [];
        foreach ($asked as $position => $one) {
            $membership = $one['membership'];
            foreach ($linesOf[$membership->public_id] ?? [] as $key) {
                $at = $givenBack[$key] ?? null;
                if ($at !== null && (! isset($since[$membership->id]) || $at > $since[$membership->id])) {
                    $reasons[$position] = $words;
                    break;
                }
            }
        }

        return $reasons;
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
