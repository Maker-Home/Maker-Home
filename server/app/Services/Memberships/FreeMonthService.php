<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\Memberships\FreeMonths;
use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\NamedLock;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Memberships\MembershipStatus;
use App\Jobs\Memberships\SendFreeMonthsNotice;
use App\Models\Memberships\FreeMonthGrant;
use App\Models\Memberships\Membership;
use App\Models\People\Household;
use App\Services\Billing\BillingSchedule;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\IntegrationKeys\ResponsiblePerson;
use App\Support\ActedBy;
use App\Support\Refusal;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * The one writer of the free months given to memberships (docs/design.md PAY-73, REF-4): it gives them, by an
 * admin's act or through the one door the system gives them by for a record of its own, and takes a grant
 * back. Giving writes one row and moves nothing else: no invoice, no charge, no credit and no day of the
 * membership. A free month is not money, so it is never refunded, never paid out and never becomes credit.
 *
 * Giving takes the membership's row `FOR UPDATE`, as every admin's act on one membership does, and refuses a
 * membership that does not renew, sponsored or canceled, one lapsed or ended, and one that covers the person
 * answerable for the act, the maker of a key among them, or that they pay for, as its payer or its household's:
 * nobody gives free months to a membership they would gain from. A
 * giving for a record elsewhere names that record, and a repeat that names it answers the first grant. The
 * payer is told once, by a notice pushed in the giving's transaction, where an admin or a key gave them; what
 * the system gives for a record of its own is told by the part that owns the record.
 *
 * Taking back takes the payer's lock of the billing schedule first, as a run does, and then the grant's row
 * `FOR UPDATE` ({@see holdToTakeBack()}), so a run and a taking back take turns and the later sees the
 * earlier's lines. A grant with a month used is refused; one with none is taken back whole and kept on record,
 * marked. A grant taken back already is answered as it stands. It gives nothing to anyone.
 *
 * The reason is written for the member, but is a person's words about them, so it is never logged.
 */
final readonly class FreeMonthService implements FreeMonths
{
    /** The name of the price rule that takes a free month off a term's line, which the months used are counted by. */
    public const string RULE = 'freeMonth';

    /** The most months one grant gives. */
    public const int MOST_MONTHS = 12;

    /** The most characters of a reason. */
    public const int MOST_REASON = 500;

    /** How long a taking back waits for a run of the payer's account, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction of each write. Its default connection is asked at each call.
     * @param  NamedLock  $locks  The billing schedule's lock of the payer.
     * @param  MembershipStatuses  $statuses  Whether the membership has lapsed or ended.
     * @param  MembershipDays  $days  Today, and the moment now.
     * @param  MembershipCoverage  $coverage  Whom a membership covers.
     * @param  ResponsiblePerson  $responsible  The person answerable for the act.
     * @param  KeyColumns  $keyColumns  Writes who did it.
     * @param  FreeMonthCounts  $counts  The months used and left.
     * @param  Dispatcher  $jobs  Pushes the notice of a giving.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private NamedLock $locks,
        private MembershipStatuses $statuses,
        private MembershipDays $days,
        private MembershipCoverage $coverage,
        private ResponsiblePerson $responsible,
        private KeyColumns $keyColumns,
        private FreeMonthCounts $counts,
        private Dispatcher $jobs,
        private LoggerInterface $log,
    ) {}

    /**
     * Give a membership free months.
     *
     * @param  Membership  $membership  The membership.
     * @param  int  $months  How many, 1 to 12.
     * @param  string  $reason  Why, written for the member; up to 500 characters.
     * @param  ActedBy  $grantedBy  Who or what gives them.
     * @param  ?string  $sourceRecord  The record they are given for; null for an admin's act.
     * @return FreeMonthGrant|Refusal The grant. A refusal with code `membershipEnded` for a membership lapsed or
     *                                ended, `notRenewing` for one sponsored or canceled, or `ownRecord` for one
     *                                that covers or is paid for by the person answerable for the act.
     *
     * @throws \LogicException For a count of months or a reason outside its bounds.
     */
    #[\Override]
    public function grant(Membership $membership, int $months, string $reason, ActedBy $grantedBy, ?string $sourceRecord): FreeMonthGrant|Refusal
    {
        $length = mb_strlen(trim($reason));
        if ($months < 1 || $months > self::MOST_MONTHS || $length < 1 || $length > self::MOST_REASON || ($sourceRecord !== null && trim($sourceRecord) === '')) {
            throw new \LogicException('A grant gives 1 to 12 months, with a reason of 1 to 500 characters, and names a record only by its id.');
        }

        return $this->connections->connection()->transaction(function () use ($membership, $months, $reason, $grantedBy, $sourceRecord): FreeMonthGrant|Refusal {
            $stored = Membership::query()->whereKey($membership->id)->lockForUpdate()->firstOrFail();
            if ($sourceRecord !== null) {
                $given = FreeMonthGrant::query()->where('source_record', $sourceRecord)->first();
                if ($given !== null) {
                    return $given;
                }
            }
            $refusal = $this->refusalToGive($stored, $grantedBy);
            if ($refusal !== null) {
                return $refusal;
            }
            $grant = new FreeMonthGrant([
                'membership_id' => $stored->id,
                'months' => $months,
                'reason' => trim($reason),
                'source_record' => $sourceRecord,
                ...$this->keyColumns->columns($grantedBy, 'free_month_grants', 'granted'),
            ]);
            $grant->save();
            $this->log->info('A membership was given free months', ['membershipId' => $stored->public_id, 'freeMonthGrantId' => $grant->public_id, 'months' => $months]);
            if (! $grantedBy->isSystem()) {
                $this->jobs->dispatch(new SendFreeMonthsNotice($grant->public_id));
            }

            return $grant;
        });
    }

    /**
     * Take a grant back, where none of its months is used.
     *
     * @param  FreeMonthGrant  $grant  The grant.
     * @param  ActedBy  $by  Who takes it back: an admin, or an integration key.
     * @return FreeMonthGrant|Refusal The grant as it now stands. A refusal with code `freeMonthsUsed` for one
     *                                with a month used, or `unavailable` while a run of the payer's account holds
     *                                its lock past the wait.
     */
    public function takeBack(FreeMonthGrant $grant, ActedBy $by): FreeMonthGrant|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($grant, $by): FreeMonthGrant|Refusal {
            $stored = $this->holdToTakeBack($grant);
            if ($stored instanceof Refusal || $stored->isTakenBack()) {
                return $stored;
            }
            $membership = Membership::query()->whereKey($stored->membership_id)->firstOrFail();
            if ($this->counts->usedByGrant($membership, [$stored])[$stored->id] > 0) {
                return new Refusal(RefusalCode::FreeMonthsUsed, "You can't take these free months back: one of them has been used.", 'A renewal used a month of the grant, and a grant is taken back only whole (PAY-73).');
            }
            $stored->fill(['taken_back_at' => $this->days->now(), ...$this->keyColumns->columns($by, 'free_month_grants', 'taken_back')]);
            $stored->save();
            $this->log->info('A membership\'s free months were taken back', ['membershipId' => $membership->public_id, 'freeMonthGrantId' => $stored->public_id]);

            return $stored;
        });
    }

    /**
     * Take, inside the caller's transaction, the locks a taking back takes, in its order: the billing
     * schedule's lock of the payer of the grant's membership, and then the grant's row `FOR UPDATE`.
     *
     * @param  FreeMonthGrant  $grant  The grant.
     * @return FreeMonthGrant|Refusal The grant as stored, under its lock. A refusal with code `unavailable`
     *                                while a run of the payer's account holds its lock past the wait.
     */
    public function holdToTakeBack(FreeMonthGrant $grant): FreeMonthGrant|Refusal
    {
        $membership = Membership::query()->whereKey($grant->membership_id)->firstOrFail();
        $household = $membership->household_id === null ? null : Household::query()->whereKey($membership->household_id)->first();
        $payerKey = $household === null ? $membership->payer_person_id : $household->payer_person_id;
        if (! $this->locks->acquireForTransaction(BillingSchedule::LOCK.$payerKey, self::LOCK_WAIT_SECONDS)) {
            return new Refusal(RefusalCode::Unavailable, 'This account is being billed right now. Try again shortly.', 'A run of the billing schedule held the payer\'s lock past the wait.');
        }

        return FreeMonthGrant::query()->whereKey($grant->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * The free months each of some memberships has left, worked out now.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return array<int, int> By the membership's row key.
     */
    #[\Override]
    public function getMonthsLeftByMembership(array $memberships): array
    {
        return $this->counts->leftOf($memberships);
    }

    /**
     * Why a membership may not be given free months by who acts; null where it may.
     *
     * @param  Membership  $membership  The membership, under its lock.
     * @param  ActedBy  $by  Who acts.
     */
    private function refusalToGive(Membership $membership, ActedBy $by): ?Refusal
    {
        $answerable = $this->responsible->of($by);
        if ($answerable !== null && $this->coverage->gainsFrom($membership, $answerable->id)) {
            return new Refusal(RefusalCode::OwnRecord, "You can't give free months to a membership you hold or pay for. Another admin does.", 'The membership covers the caller, or the maker of the integration key that calls, or they pay for it as its payer or its household\'s, and nobody gives free months to a membership they would gain from (PAY-73).');
        }
        $status = $this->statuses->getDetailsByMembership([$membership])[$membership->id]->getStatusOn($this->days->today(), false);
        if ($status === MembershipStatus::Ended || $status === MembershipStatus::Lapsed) {
            return new Refusal(RefusalCode::MembershipEnded, "You can't give free months to a membership that has lapsed or ended.", "The membership's own standing today is {$status->value}; a free month covers a renewal, and it has none (PAY-73).");
        }
        if ($membership->isSponsored() || $membership->canceled_at !== null) {
            return new Refusal(RefusalCode::NotRenewing, "You can't give free months to a membership that does not renew.", 'The membership is sponsored or canceled, so no renewal is left for a free month to cover (PAY-73).');
        }

        return null;
    }
}
