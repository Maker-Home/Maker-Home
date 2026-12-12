<?php

declare(strict_types=1);

namespace App\Services\BillingSwitch;

use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\NamedLock;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Memberships\MembershipBiller;
use App\Models\Memberships\Membership;
use App\Services\Billing\BillingDays;
use App\Services\Billing\BillingSchedule;
use App\Services\Billing\MembershipDueItems;
use App\Services\People\StandingPeople;
use App\Support\Api\StandardRefusals;
use App\Support\Audit\RecordGone;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Switching a membership's biller, between the import source and this system (docs/design.md MIG-14,
 * MIG-16, MIG-7, PAY-33): the one step that hands a membership from one biller to the other, so that it
 * is never billed by both or by neither. It calls nothing outside: no payment company holds a schedule of
 * a renewal (question 43), and the renewal at the source is stopped, or started again, by hand there.
 *
 * Everything is one transaction, in this order. The payer's billing lock is taken first, the lock the
 * billing schedule takes before it reads what is due, so a billing run of that payer and a switch never
 * interleave; the payer is held, then the membership's row is taken for update, the order a merge takes.
 *
 * - **To this system,** {@see BillerSwitchReadiness} is asked again under those locks, with the reason
 *   given, and its first refusal stands. The billing day is then written from the day after the source's
 *   last paid day ({@see BillingDays::takeOver()}), and the biller changed. The schedule bills a term from
 *   the day after its last paid day, and on every day after until it is invoiced, so the first term billed
 *   here is the one after the last day paid at the source, and a day already passed is billed by the next
 *   run. Nothing is charged by the switch itself.
 * - **Back to the source,** it is refused without a reason; where no live link leads to it from a
 *   source; while a term invoiced here for it is unpaid; until it has been brought from the source in the
 *   last 15 minutes; while a run of the source waits or runs; and while the source's last paid day is before the last day paid here, so the source
 *   never charges for days paid here. Then the biller changes, and the schedule bills it no more.
 *
 * Setting the biller it has answers it as it is and writes nothing. A refusal at any step leaves
 * everything as it was.
 */
final readonly class BillerSwitches
{
    /** How long a switch waits for a billing run of the same payer, in seconds, as a run waits for another. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /** The day in words a person reads. */
    private const string DAY_WORDS = 'l, F j, Y';

    /**
     * @param  ConnectionResolverInterface  $connections  The switch's transaction. Its default connection is asked at each call.
     * @param  NamedLock  $locks  The payer's billing lock.
     * @param  StandingPeople  $people  Holds the payer.
     * @param  MembershipDueItems  $dueItems  Who pays, and whether a term invoiced here is unpaid.
     * @param  BillerSwitchReadiness  $readiness  The one decider of a switch to this system.
     * @param  BillingDays  $billingDays  Writes the billing day of a membership handed over.
     * @param  MembershipRepository  $memberships  The one place the biller changes.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private NamedLock $locks,
        private StandingPeople $people,
        private MembershipDueItems $dueItems,
        private BillerSwitchReadiness $readiness,
        private BillingDays $billingDays,
        private MembershipRepository $memberships,
    ) {}

    /**
     * Have a biller bill a membership from today.
     *
     * @param  Membership  $membership  The membership; it is given the stored values after the change.
     * @param  MembershipBiller  $to  Who bills it from today.
     * @param  ?string  $reason  Why, as the admin wrote it; null for none.
     * @return Membership|Refusal The membership as it stands, or a refusal: `unavailable` while a billing
     *                            run of the payer holds it past the wait; `notFound` for a payer merged
     *                            away; to this system, the first refusal of {@see BillerSwitchReadiness},
     *                            or what writing the billing day refuses; back to the source,
     *                            `invalidArgument`, `sourceRecordStale` or `runInProgress`.
     */
    public function set(Membership $membership, MembershipBiller $to, ?string $reason): Membership|Refusal
    {
        $reason = $reason === null || trim($reason) === '' ? null : trim($reason);

        return $this->change($membership, $to, $reason, $reason);
    }

    /**
     * Switch a membership the source bills to this system as the automatic switch does (docs/design.md
     * MIG-16): the same step, transaction and locks as {@see set()}, with the decider asked as for a switch
     * with no reason given, so a payer with no card is refused `noSavedMethod`; the words are only recorded
     * as why its biller changed.
     *
     * @param  Membership  $membership  The membership; it is given the stored values after the change.
     * @param  string  $recordedAs  The words recorded as why its biller changed.
     * @return Membership|Refusal As {@see set()} answers a switch to this system with no reason.
     */
    public function setAutomatically(Membership $membership, string $recordedAs): Membership|Refusal
    {
        return $this->change($membership, MembershipBiller::Here, null, $recordedAs);
    }

    /**
     * The one step, in one transaction under the payer's billing lock.
     *
     * @param  Membership  $membership  The membership; it is given the stored values after the change.
     * @param  MembershipBiller  $to  Who bills it from today.
     * @param  ?string  $reason  The reason an admin gave, which the decider is asked with; null for none.
     * @param  ?string  $recordedAs  The words recorded as why its biller changed; null for none.
     */
    private function change(Membership $membership, MembershipBiller $to, ?string $reason, ?string $recordedAs): Membership|Refusal
    {
        try {
            return $this->connections->connection()->transaction(function () use ($membership, $to, $reason, $recordedAs): Membership|Refusal {
                $doing = $to === MembershipBiller::Here ? 'switch this membership' : 'hand this membership back';
                $payer = $this->dueItems->payerOf($membership);
                if (! $this->locks->acquireForTransaction(BillingSchedule::LOCK.$payer->id, self::LOCK_WAIT_SECONDS)) {
                    return new Refusal(RefusalCode::Unavailable, "You can't {$doing} while it is being billed. Try again in a minute.", 'A billing run of the payer held their billing lock past the wait.');
                }
                $this->people->hold($payer);
                $stored = Membership::query()->whereKey($membership->id)->lockForUpdate()->first();
                if ($stored === null) {
                    return StandardRefusals::notFound();
                }
                if ($this->dueItems->payerOf($stored)->id !== $payer->id) {
                    return new Refusal(RefusalCode::Unavailable, "You can't {$doing} because who pays for it just changed. Open it again and try again.", 'The payer changed between reading it and taking their billing lock.');
                }
                if ($stored->billed_by !== $to) {
                    $refused = $to === MembershipBiller::Here ? $this->toHere($stored, $reason, $recordedAs) : $this->handBack($stored, $reason);
                    if ($refused !== null) {
                        return $refused;
                    }
                }
                $membership->setRawAttributes($stored->getAttributes(), true);

                return $membership;
            });
        } catch (RecordGone) {
            return StandardRefusals::notFound();
        }
    }

    /**
     * Take the locks a switch takes, in its order, before anything is read (docs/design.md API-26): the payer's
     * billing lock, the payer's row, then the membership's. What the check of the switch's `If-Match` takes
     * first, so the tag is compared under the locks the switch then takes again. Where a billing run of the
     * payer holds the billing lock past the wait, no row is locked, since the run may be waiting for one: the
     * membership is read as it stands, and the switch, asking for the lock again, is refused `unavailable`.
     *
     * @param  Membership  $membership  The membership as the caller holds it.
     * @return ?Membership The membership as stored, its row locked where the billing lock was taken; null
     *                     where it is gone.
     *
     * @throws RecordGone When the payer was merged meanwhile.
     */
    public function holdToSwitch(Membership $membership): ?Membership
    {
        $payer = $this->dueItems->payerOf($membership);
        if (! $this->locks->acquireForTransaction(BillingSchedule::LOCK.$payer->id, self::LOCK_WAIT_SECONDS)) {
            return Membership::query()->whereKey($membership->id)->first();
        }
        $this->people->hold($payer);

        return Membership::query()->whereKey($membership->id)->lockForUpdate()->first();
    }

    /**
     * Switch a membership the source bills to this system, inside the switch's transaction and locks.
     *
     * @param  Membership  $stored  The membership, locked.
     * @param  ?string  $reason  The reason an admin gave, which the decider is asked with; null for none.
     * @param  ?string  $recordedAs  The words recorded as why its biller changed; null for none.
     * @return ?Refusal Null once switched.
     */
    private function toHere(Membership $stored, ?string $reason, ?string $recordedAs): ?Refusal
    {
        $refusals = $this->readiness->refusals($this->readiness->getDetails([$stored])[$stored->id], $reason);
        if ($refusals !== []) {
            return $refusals[0];
        }
        $day = $this->billingDays->takeOver($stored);
        if ($day instanceof Refusal) {
            return $day;
        }
        $this->memberships->changeBiller($stored, MembershipBiller::Here, $recordedAs);

        return null;
    }

    /**
     * Hand a membership billed here back to the source, inside the switch's transaction and locks.
     *
     * @param  Membership  $stored  The membership, locked.
     * @param  ?string  $reason  Why; null for none.
     * @return ?Refusal Null once handed back.
     */
    private function handBack(Membership $stored, ?string $reason): ?Refusal
    {
        if ($reason === null) {
            $message = 'You can\'t hand this membership back without a reason.';

            return new Refusal(RefusalCode::InvalidArgument, $message, 'A hand-back to the import source gives a reason.', ['reason' => $message]);
        }
        $details = $this->readiness->getDetails([$stored])[$stored->id];
        if (! $details->source->isLinked()) {
            return self::notHandedBack('You can\'t hand this membership back until it is linked to its record at the source.', 'No live link leads to the membership from an import source.');
        }
        if ($this->dueItems->lastTermUnpaid($stored)) {
            return self::notHandedBack('You can\'t hand this membership back while its invoice here is unpaid.', 'A term invoiced here for the membership still owes something.');
        }
        $refusals = $this->readiness->refusals($details, $reason);
        foreach ([
            RefusalCode::SourceRecordStale->value => 'You can\'t hand this membership back until it has been refreshed from the source in the last 15 minutes.',
            RefusalCode::RunInProgress->value => 'You can\'t hand this membership back while an import from the source is running. Try again when it is done.',
        ] as $code => $message) {
            foreach ($refusals as $refusal) {
                if ($refusal->code->value === $code) {
                    return new Refusal($refusal->code, $message, $refusal->devMessage);
                }
            }
        }
        $paidHere = $details->paidThrough;
        if ($paidHere !== null && ($details->source->paidThrough === null || $details->source->paidThrough < $paidHere)) {
            $day = CarbonImmutable::parse($paidHere)->format(self::DAY_WORDS);

            return self::notHandedBack("You can't hand this membership back until the source's renewal day is on or after {$day}, the last day paid here. Change it there, then refresh it.", 'The source\'s last paid day is before the last day paid here, so the source would charge for days paid here.');
        }
        $this->memberships->changeBiller($stored, MembershipBiller::ImportSource, $reason);

        return null;
    }

    /**
     * A hand-back refused, naming the membership.
     *
     * @param  string  $message  What the admin can't do, and what to do first.
     * @param  string  $devMessage  Why, for a developer.
     */
    private static function notHandedBack(string $message, string $devMessage): Refusal
    {
        return new Refusal(RefusalCode::InvalidArgument, $message, $devMessage, ['membership' => $message]);
    }
}
