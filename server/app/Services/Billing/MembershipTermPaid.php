<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Contracts\HookAnnouncer;
use App\Contracts\Ledger\PaidLineHandler;
use App\Contracts\Memberships\Memberships;
use App\Contracts\Memberships\MembershipStandings;
use App\Enums\Catalogue\HookName;
use App\Enums\Memberships\MembershipWriter;
use App\Models\Memberships\MembershipPeriod;
use App\Models\People\Person;
use App\Support\Ledger\PaidLine;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * What follows a membership's term paid in full (docs/design.md PAY-7, PAY-24, PAY-29, PAY-33; decisions
 * 11 and 29 of the plan): the one writer of a membership's paid span, the first one included. In the
 * transaction that leaves the line paid in full it first begins the account's billing day for the term,
 * before anything locks the membership ({@see BillingDays::begin()}), which writes a day only at a first
 * term here or when a member comes back after an end; then it records the span the line paid for, under
 * the writer `payment`, which the biller guard refuses while the import source bills the membership. A
 * term after the first is a renewal, and `membership.renewed` is announced; that a membership began is
 * phase 1's announcer's, from the dates (ruling AG-12).
 *
 * By then the payment company may have taken the money, so it never refuses: whatever stops it is thrown,
 * and the ledger then records the payment again without any handler, as a payment and a credit awaiting
 * the treasurer's decision. So money for a membership that cannot be recorded is never lost.
 */
final readonly class MembershipTermPaid implements PaidLineHandler
{
    /**
     * @param  Memberships  $memberships  Finds the membership and records its span.
     * @param  MembershipStandings  $standings  Whether it was paid for before.
     * @param  BillingDays  $billingDays  Begins the account's day.
     * @param  HookAnnouncer  $hooks  Announces the renewal.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private Memberships $memberships,
        private MembershipStandings $standings,
        private BillingDays $billingDays,
        private HookAnnouncer $hooks,
        private LoggerInterface $log,
    ) {}

    /**
     * Record the term the line paid for.
     *
     * @param  PaidLine  $paid  The line paid in full, with its invoice.
     *
     * @throws \RuntimeException When the line names no membership or no term, or the day or the span is
     *                           refused: the payment is then recorded awaiting a decision.
     */
    #[\Override]
    public function paid(PaidLine $paid): void
    {
        $line = $paid->line;
        $membership = $this->memberships->find($line->for_record);
        if ($membership === null) {
            throw new \RuntimeException('A membership term was paid for a membership that is not on file.');
        }
        if ($line->term_starts_on === null || $line->term_ends_on === null) {
            throw new \RuntimeException('A membership term was paid with no days to record.');
        }
        $renewal = $this->standings->factsOf([$membership])[$membership->id]->spans !== [];
        $day = $this->billingDays->begin($membership, $line->term_starts_on);
        if ($day instanceof Refusal) {
            throw new \RuntimeException("The billing day of a paid membership term was refused: {$day->code->value}.");
        }
        $period = $this->memberships->recordPeriod($membership, $line->term_starts_on, $line->term_ends_on, MembershipWriter::Payment);
        if (! $period instanceof MembershipPeriod) {
            throw new \RuntimeException("A paid membership term was refused: {$period->code->value}.");
        }
        $this->log->info('Membership term recorded', ['membershipId' => $membership->public_id, 'lineId' => $line->public_id, 'startsOn' => $line->term_starts_on, 'paidThrough' => $line->term_ends_on, 'billingDay' => $day->countedFrom]);
        if ($renewal) {
            $holder = Person::query()->whereKey($membership->person_id)->first();
            $this->hooks->announce(HookName::MembershipRenewed, [
                'membershipId' => $membership->public_id,
                'personId' => $holder?->public_id,
                'startsOn' => $line->term_starts_on,
                'paidThrough' => $line->term_ends_on,
            ]);
        }
    }
}
