<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Contracts\HookAnnouncer;
use App\Contracts\Ledger\PaidLineHandler;
use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\Memberships\MembershipStatuses;
use App\Enums\Catalogue\HookName;
use App\Enums\Memberships\MembershipWriter;
use App\Models\Memberships\MembershipPeriod;
use App\Models\People\Person;
use App\Services\Memberships\FirstTermStarts;
use App\Services\Memberships\MembershipPlans;
use App\Support\Ledger\PaidLine;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * What follows a membership's term paid in full (docs/design.md PAY-7, PAY-24, PAY-29, PAY-33, MEM-24; decisions
 * 11 and 29 of the plan): the one writer of a membership's paid span, the first one included. In the
 * transaction that leaves the line paid in full it first begins the account's billing day for the term,
 * before anything locks the membership ({@see BillingDays::begin()}), which writes a day only at a first
 * term here or when a member comes back after an end; then it records the span the line paid for, under
 * the writer `payment`, which the biller guard refuses while the import source bills the membership. A
 * term after the first is a renewal, and `membership.renewed` is announced; that a membership began is
 * phase 1's announcer's, from the dates (ruling AG-12).
 *
 * A first term whose plan names a program has no last day on its line (MEM-24), and its span is recorded with
 * no end, which is cover with nothing due, so the span always matches its line. Paid by a holder who has
 * completed the program, the term is started at once from its first day ({@see FirstTermStarts::start()});
 * otherwise no billing day is begun and the term starts later.
 *
 * By then the payment company may have taken the money, so it never refuses: whatever stops it is thrown,
 * and the ledger then records the payment again without any handler, as a payment and a credit awaiting
 * the treasurer's decision. So money for a membership that cannot be recorded is never lost.
 */
final readonly class MembershipTermPaid implements PaidLineHandler
{
    /**
     * @param  MembershipRepository  $memberships  Finds the membership and records its span.
     * @param  MembershipStatuses  $statuses  Whether it was paid for before.
     * @param  BillingDays  $billingDays  Begins the account's day.
     * @param  HookAnnouncer  $hooks  Announces the renewal.
     * @param  LoggerInterface  $log  The log.
     * @param  FirstTermStarts  $firstTerms  Whether the holder has completed the plan's program.
     * @param  MembershipPlans  $plans  The plan the term is billed at.
     */
    public function __construct(
        private MembershipRepository $memberships,
        private MembershipStatuses $statuses,
        private BillingDays $billingDays,
        private HookAnnouncer $hooks,
        private LoggerInterface $log,
        private FirstTermStarts $firstTerms,
        private MembershipPlans $plans,
    ) {}

    /**
     * Record the term the line paid for.
     *
     * @param  PaidLine  $paid  The line paid in full, with its invoice.
     *
     * @throws \RuntimeException When the line names no membership or no first day, or the day or the span is
     *                           refused: the payment is then recorded awaiting a decision.
     */
    #[\Override]
    public function handlePaid(PaidLine $paid): void
    {
        $line = $paid->line;
        $membership = $this->memberships->find($line->for_record);
        if ($membership === null) {
            throw new \RuntimeException('A membership term was paid for a membership that is not on file.');
        }
        if ($line->term_starts_on === null) {
            throw new \RuntimeException('A membership term was paid with no days to record.');
        }
        $startsOn = $line->term_starts_on;
        $paidThrough = $line->term_ends_on;
        $startsNow = false;
        if ($paidThrough === null) {
            // A first term whose days wait for the plan's program (MEM-24): its span is recorded with no end, as its
            // line has none, so a refund or a void of the line takes that span off. A holder who has completed the
            // program by now starts it at once from its first day; otherwise no billing day is begun until it starts.
            $plan = $this->plans->on($membership, $startsOn);
            $holder = Person::query()->whereKey($membership->person_id)->firstOrFail();
            $startsNow = $plan->first_term_program_id === null || $this->firstTerms->completes($plan, $holder);
        }
        $renewal = $this->statuses->getDetailsByMembership([$membership])[$membership->id]->spans !== [];
        $day = null;
        if ($paidThrough !== null || $startsNow) {
            // Begun before anything locks the membership, as the billing day asks; a start begins the same day.
            $day = $this->billingDays->begin($membership, $startsOn);
            if ($day instanceof Refusal) {
                throw new \RuntimeException("The billing day of a paid membership term was refused: {$day->code->value}.");
            }
        }
        $period = $this->memberships->recordPeriod($membership, $startsOn, $paidThrough, MembershipWriter::Payment);
        if (! $period instanceof MembershipPeriod) {
            throw new \RuntimeException("A paid membership term was refused: {$period->code->value}.");
        }
        if ($startsNow) {
            $started = $this->firstTerms->start($membership, $startsOn, MembershipWriter::ProgramCompleted);
            if ($started instanceof Refusal) {
                throw new \RuntimeException("A first term paid after its program was completed was not started: {$started->code->value}.");
            }
        }
        $this->log->info('Membership term recorded', ['membershipId' => $membership->public_id, 'lineId' => $line->public_id, 'startsOn' => $startsOn, 'paidThrough' => $paidThrough, 'billingDay' => $day?->countedFrom]);
        if ($renewal) {
            $holder = Person::query()->whereKey($membership->person_id)->first();
            $this->hooks->announce(HookName::MembershipRenewed, [
                'membershipId' => $membership->public_id,
                'personId' => $holder?->public_id,
                'startsOn' => $startsOn,
                'paidThrough' => $paidThrough,
            ]);
        }
    }
}
