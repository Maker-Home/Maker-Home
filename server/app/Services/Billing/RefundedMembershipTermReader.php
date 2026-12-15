<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Contracts\Memberships\RefundedMembershipTerms;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\InvoiceLine;
use App\Models\Memberships\Membership;
use App\Services\Ledger\LedgerReader;
use App\Services\PaymentReports\RefundedTerms;

/**
 * The terms of memberships that are no longer paid because what paid them went back (docs/design.md PAY-7,
 * PAY-10, MEM-6, R567, P6): a term refunded whole with the paid-through day moved back
 * ({@see RefundedTerms}), and a term paid in full and then given back whole with a void among what gave it
 * back, by voids alone or by voids and refunds together ({@see LedgerReader::givenBackWhole()}). Standing
 * takes the span of each such term off, the same way whichever gave the money back. A term given back in
 * part keeps its span, as does a term refunded whole with the day left where it was. A first term that waited
 * for a program has no last day on its line, and is given back with none, so the span its payment recorded with
 * no end is the one taken off (MEM-24). Each line counts once,
 * and nothing is stored: it is worked out each time it is asked.
 */
final readonly class RefundedMembershipTermReader implements RefundedMembershipTerms
{
    /**
     * @param  RefundedTerms  $refunded  The terms refunded with the day moved back.
     * @param  LedgerReader  $ledger  Which voided lines were given back whole.
     */
    public function __construct(
        private RefundedTerms $refunded,
        private LedgerReader $ledger,
    ) {}

    /**
     * The terms given back of each of some memberships, once for each line given back.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return array<int, list<array{startsOn: string, paidThrough: ?string}>>
     */
    #[\Override]
    public function getByMembership(array $memberships): array
    {
        if ($memberships === []) {
            return [];
        }
        $lines = $this->refunded->linesOf($memberships);
        $keys = [];
        foreach ($memberships as $membership) {
            $keys[$membership->public_id] = $membership->id;
        }
        $voided = InvoiceLine::query()
            ->where('type', InvoiceLineType::MembershipTerm->value)
            ->whereIn('for_record', array_keys($keys))
            ->whereNotNull('term_starts_on')
            ->whereIn('id', InvoiceAdjustment::query()->where('type', LedgerAdjustmentType::Void->value)->select('invoice_line_id'))
            ->orderBy('id')->get()->all();
        $whole = $this->ledger->givenBackWhole(array_values(array_map(static fn (InvoiceLine $line): int => $line->id, $voided)));
        foreach ($voided as $line) {
            $key = $keys[$line->for_record] ?? null;
            if ($key !== null && isset($whole[$line->id]) && $line->term_starts_on !== null) {
                $lines[$key][$line->id] = ['startsOn' => $line->term_starts_on, 'paidThrough' => $line->term_ends_on];
            }
        }
        $terms = [];
        foreach ($lines as $key => $byLine) {
            $terms[$key] = array_values($byLine);
        }

        return $terms;
    }
}
