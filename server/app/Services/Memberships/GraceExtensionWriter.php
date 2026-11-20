<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\People\Households;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Memberships\Standing;
use App\Models\Memberships\GraceExtension;
use App\Models\Memberships\Membership;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\IntegrationKeys\ResponsiblePerson;
use App\Support\ActedBy;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * The one writer of an admin's extension of the grace of one membership, and of its clearing
 * (docs/design.md PAY-26, MEM-6): each is a new row, never a change of one, so the newest answers from the
 * day it was made and the days before read as they did. Extending moves only the day standing lapses: it
 * collects nothing, raises nothing and creates nothing owed. The same day and reason again is answered
 * as it stands and adds nothing. Grace is extended only while the membership stands in grace; a
 * membership that has ended is refused, and so is one that covers the person answerable for the act, the maker of a key among them: nobody extends their own grace. The
 * reason is the admin's own words about a person, so it is never logged.
 */
final readonly class GraceExtensionWriter
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction of each write. Its default connection is asked at each call.
     * @param  MembershipStandings  $standings  Whether the membership has ended.
     * @param  GraceExtensionService  $extensions  The newest row.
     * @param  MembershipDays  $days  Today.
     * @param  Households  $households  Whom a household's membership covers today.
     * @param  ResponsiblePerson  $responsible  The person answerable for the act.
     * @param  KeyColumns  $keyColumns  Writes who did it.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private MembershipStandings $standings,
        private GraceExtensionService $extensions,
        private MembershipDays $days,
        private Households $households,
        private ResponsiblePerson $responsible,
        private KeyColumns $keyColumns,
        private LoggerInterface $log,
    ) {}

    /**
     * Extend a membership's grace to a day.
     *
     * @param  Membership  $membership  The membership.
     * @param  ActedBy  $by  Who extends it: an admin, or an integration key.
     * @param  string  $until  The last day of grace, `Y-m-d`, today or later.
     * @param  string  $reason  Why, in the admin's words.
     * @return GraceExtension|Refusal The extension in force. A refusal with code `membershipEnded` for a
     *                                membership that has ended, `notInGrace` for one pending, in good
     *                                standing or lapsed, or `ownRecord` for one that covers the person answerable for
     *                                the act.
     */
    public function extend(Membership $membership, ActedBy $by, string $until, string $reason): GraceExtension|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($membership, $by, $until, $reason): GraceExtension|Refusal {
            $stored = $this->held($membership, $by, true);
            if ($stored instanceof Refusal) {
                return $stored;
            }
            $newest = $this->extensions->newestOf($stored);
            if ($newest !== null && $newest->until === $until && $newest->reason === $reason) {
                return $newest;
            }

            return $this->added($stored, $by, $until, $reason);
        });
    }

    /**
     * Clear the extension of a membership's grace, so its plan's grace stands again from today.
     *
     * @param  Membership  $membership  The membership.
     * @param  ActedBy  $by  Who clears it: an admin, or an integration key.
     * @return GraceExtension|Refusal The clearing. A refusal with code `noGraceExtension` where the newest
     *                                row is no extension, `membershipEnded` for a membership that has ended,
     *                                or `ownRecord` for one that covers the person answerable for the act.
     */
    public function clear(Membership $membership, ActedBy $by): GraceExtension|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($membership, $by): GraceExtension|Refusal {
            $stored = $this->held($membership, $by, false);
            if ($stored instanceof Refusal) {
                return $stored;
            }
            if ($this->extensions->newestOf($stored)?->isExtension() !== true) {
                return new Refusal(RefusalCode::NoGraceExtension, "This membership's grace was not extended.", 'The newest row of the membership\'s grace extensions is no extension, so there is nothing to clear.');
            }

            return $this->added($stored, $by, null, null);
        });
    }

    /**
     * The membership as stored, under its lock, where it may be changed: not ended, not covering the person
     * answerable for the act, and, for an extension, standing in grace today by the one decider's answer.
     *
     * @param  Membership  $membership  The membership.
     * @param  ActedBy  $by  Who acts.
     * @param  bool  $extending  Whether grace is being extended, not cleared.
     */
    private function held(Membership $membership, ActedBy $by, bool $extending): Membership|Refusal
    {
        $stored = Membership::query()->whereKey($membership->id)->lockForUpdate()->firstOrFail();
        $answerable = $this->responsible->of($by);
        if ($answerable !== null && $this->covers($stored, $answerable->id)) {
            return new Refusal(RefusalCode::OwnRecord, "You can't change the grace of your own membership. Another admin does.", 'The membership covers the caller, or the maker of the integration key that calls, and nobody extends their own grace (PAY-26).');
        }
        $standing = $this->standings->factsOf([$stored])[$stored->id]->standingOn($this->days->today(), false);
        if ($standing === Standing::Ended) {
            return new Refusal(RefusalCode::MembershipEnded, "This membership has ended, so its grace can't be extended.", 'A membership whose last day has passed has no grace (MEM-9).');
        }
        if ($extending && $standing !== Standing::Grace) {
            return new Refusal(RefusalCode::NotInGrace, 'You can extend grace only while a membership is in grace.', "The membership's own standing today is {$standing->value}; an extension is given only while it is in grace (PAY-26).");
        }

        return $stored;
    }

    /**
     * Whether a membership covers a person today: its holder, the person it is answered as, or a person with
     * a place in the household it covers.
     *
     * @param  Membership  $membership  The membership.
     * @param  int  $personKey  The person's row key.
     */
    private function covers(Membership $membership, int $personKey): bool
    {
        if ($membership->person_id === $personKey || $membership->personKey() === $personKey) {
            return true;
        }

        return $membership->household_id !== null && in_array($membership->household_id, $this->households->householdKeysOn([$personKey], $this->days->today())[$personKey] ?? [], true);
    }

    /**
     * Add a row, inside the caller's transaction.
     *
     * @param  Membership  $membership  The membership, under its lock.
     * @param  ActedBy  $by  Who did it.
     * @param  ?string  $until  The last day of grace; null for a clearing.
     * @param  ?string  $reason  Why; null for a clearing.
     */
    private function added(Membership $membership, ActedBy $by, ?string $until, ?string $reason): GraceExtension
    {
        $row = new GraceExtension(['membership_id' => $membership->id, 'until' => $until, 'reason' => $reason, ...$this->keyColumns->columns($by, 'grace_extensions', 'extended')]);
        $row->save();
        $this->log->info($until === null ? 'A membership\'s grace extension was cleared' : 'A membership\'s grace was extended', ['membershipId' => $membership->public_id, 'graceExtensionId' => $row->public_id, 'until' => $until]);

        return $row;
    }
}
