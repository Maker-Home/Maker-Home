<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Contracts\People\PersonReferenceHolder;
use App\Enums\Ledger\RenewalHoldReason;
use App\Models\Billing\RenewalResumption;
use App\Models\Memberships\Membership;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Memberships\MembershipDays;
use App\Support\ActedBy;
use App\Support\People\PersonMerge;
use App\Support\Refusal;
use App\Support\Seams\RenewalHolds;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The resumptions of renewals that a term given back held (docs/design.md PAY-6, PAY-10, R567): the one
 * reader and writer of `renewal_resumptions`. An admin resumes a membership whose renewal is held because
 * its last term was refunded whole with the paid-through day moved back, or voided whole, and from then on
 * that term holds it no more ({@see ReversedTermHold}). A membership held for no such reason is answered
 * as it stands, and nothing is written, so the same press made twice is one resumption. It holds the
 * admin's references to people for a merge (MEM-14).
 */
final readonly class RenewalResumptions implements PersonReferenceHolder
{
    /** The reasons a resumption lets go of. */
    private const array RESUMED = [RenewalHoldReason::TermRefunded, RenewalHoldReason::TermVoided];

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a resumption is written in. Its default connection is asked at each call.
     * @param  RenewalHolds  $holds  Whether a term given back holds the membership now.
     * @param  MembershipDays  $days  Today.
     * @param  KeyColumns  $keyColumns  Writes who resumed it.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private RenewalHolds $holds,
        private MembershipDays $days,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Resume a membership's renewal that a term given back holds.
     *
     * @param  Membership  $membership  The membership.
     * @param  ActedBy  $by  The admin or the integration key who resumes it.
     * @return bool Whether a resumption was written: false for a membership no term given back holds.
     */
    public function resume(Membership $membership, ActedBy $by): bool
    {
        return $this->connections->connection()->transaction(function () use ($membership, $by): bool {
            Membership::query()->whereKey($membership->id)->lockForUpdate()->first();
            $held = array_filter($this->holds->heldFor($membership, $this->days->today()), static fn (RenewalHoldReason $reason): bool => in_array($reason, self::RESUMED, true));
            if ($held === []) {
                return false;
            }
            (new RenewalResumption(['membership_id' => $membership->id, ...$this->keyColumns->columns($by, 'renewal_resumptions', 'resumed')]))->save();

            return true;
        });
    }

    /**
     * When a membership's renewal was last resumed; null where it never was.
     *
     * @param  Membership  $membership  The membership.
     */
    public function latestOf(Membership $membership): ?CarbonImmutable
    {
        return RenewalResumption::query()->where('membership_id', $membership->id)->orderByDesc('id')->first()?->created_at;
    }

    /**
     * When each of some memberships' renewal was last resumed, as {@see latestOf()} reads one, in one
     * statement.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return array<int, CarbonImmutable> By the memberships' row keys; one never resumed is left out.
     */
    public function latestAmong(array $memberships): array
    {
        if ($memberships === []) {
            return [];
        }
        $latest = [];
        foreach (RenewalResumption::query()->whereIn('membership_id', array_map(static fn (Membership $membership): int => $membership->id, $memberships))->orderByDesc('id')->get() as $resumption) {
            if (! array_key_exists($resumption->membership_id, $latest)) {
                $latest[$resumption->membership_id] = $resumption->created_at;
            }
        }

        return $latest;
    }

    /**
     * Nothing here stops a merge.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move the admin of each resumption the person merged made to the person kept.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        foreach (RenewalResumption::query()->where('resumed_by_person_id', $merge->from->id)->orderBy('id')->get() as $resumption) {
            $resumption->movePersonReference('resumed_by_person_id', $merge);
        }
    }
}
