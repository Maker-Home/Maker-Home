<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\Ledger\RefundsUnderWay;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\Ledger\InvoiceLine;
use App\Models\Memberships\Membership;
use App\Services\Ledger\Ledger;
use App\Services\PaymentReports\OwnCancelGiveBacks;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Ledger\PayerNoLongerStands;
use App\Support\Memberships\FirstTermRefused;
use App\Support\Memberships\WaitingFirstTerm;
use App\Support\PaymentReports\GiveBackRefused;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * The first term's payment given back whole when a member cancels while that term waits for a program
 * (docs/design.md MEM-24, MEM-9, PAY-10, EVT-7), by the one rule of a person's own cancel
 * ({@see OwnCancelGiveBacks}): to the method that paid, ordered and confirmed in the canceler's name, and as
 * credit the payer can spend at once only where it cannot go back there, and for what credit spent paid. A dispute
 * refuses the cancel, and so does a payment company that can't be reached now. The end of the membership is the
 * caller's.
 *
 * Called inside the cancel's transaction, before any row of the membership is locked: it takes the ledger locks
 * of the line's payers first, the ledger's one order, so a refund, a void or a payment of the line takes turns
 * with it.
 */
final readonly class FirstTermGiveBacks
{
    /** Why the money goes back. */
    public const string REASON = 'Membership canceled before its first term started';

    /**
     * @param  Ledger  $ledger  The payers' locks.
     * @param  OwnCancelGiveBacks  $giveBacks  The one rule of what a person's own cancel gives back.
     * @param  RefundsUnderWay  $underWay  Whether a refund of the term is still going through.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private Ledger $ledger,
        private OwnCancelGiveBacks $giveBacks,
        private RefundsUnderWay $underWay,
        private LoggerInterface $log,
    ) {}

    /**
     * The ledger's line of a membership's first term that waits: its term line from the first day of cover with no
     * last day, the latest where there are several. Null where none is on the ledger here.
     *
     * @param  Membership  $membership  The membership.
     * @param  WaitingFirstTerm  $waiting  Its first term that waits.
     */
    public function lineOf(Membership $membership, WaitingFirstTerm $waiting): ?InvoiceLine
    {
        return InvoiceLine::query()
            ->where('type', InvoiceLineType::MembershipTerm->value)
            ->where('for_record', $membership->public_id)
            ->where('term_starts_on', $waiting->coverStartsOn())
            ->whereNull('term_ends_on')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Take the ledger locks of the line's payers, the first act of the cancel's transaction.
     *
     * @param  InvoiceLine  $line  The first term's line.
     *
     * @throws FirstTermRefused With `notFound` where a payer was merged into another person meanwhile.
     */
    public function lock(InvoiceLine $line): void
    {
        try {
            $this->ledger->lockPayersOf([$line]);
        } catch (PayerNoLongerStands) {
            throw new FirstTermRefused(StandardRefusals::notFound());
        }
    }

    /**
     * Give back whole what was paid of the first term's line, under the locks {@see lock()} took, by the one rule of
     * a person's own cancel ({@see OwnCancelGiveBacks}).
     *
     * @param  Membership  $membership  The membership canceled.
     * @param  InvoiceLine  $line  The first term's line.
     * @param  ActedBy  $by  Who cancels: the refund is ordered and confirmed in their name.
     * @return array{refunded: int, credited: int} What went back to the payment methods, and what became credit, in minor units.
     *
     * @throws FirstTermRefused With `refundUnderWay` while a refund of the line is going through, or as the give-back refuses: `paymentDisputed`, `unavailable` for a payment company that can't be reached now, or any other refusal of the refund, so nothing of the cancel is written.
     */
    public function giveBack(Membership $membership, InvoiceLine $line, ActedBy $by): array
    {
        if ($this->underWay->getHeld($line) > 0) {
            throw new FirstTermRefused(new Refusal(
                RefusalCode::RefundUnderWay,
                'A refund of your membership is still going through, so it can\'t be canceled yet. Try again once it has.',
                'A refund of the first term\'s line is confirmed and not yet settled; the term is given back whole only once it is (MEM-24).',
            ));
        }
        // The whole of what each source has left of the line goes back.
        $whole = static fn (array $left, string $currency): array => ($left[$line->id] ?? 0) > 0 ? [0 => $left[$line->id]] : [];

        try {
            $given = $this->giveBacks->giveBack([$line], $whole, $by, $line->words, 'Credit from a canceled membership', 'Membership canceled', $membership->public_id);
        } catch (GiveBackRefused $refused) {
            throw new FirstTermRefused($refused->refusal);
        }
        $this->log->info('A first term that waited was given back whole at a cancel', ['membershipId' => $membership->public_id, 'invoiceLineId' => $line->public_id, 'refunded' => $given['refunded'], 'credited' => $given['credited']]);

        return ['refunded' => $given['refunded'], 'credited' => $given['credited']];
    }
}
