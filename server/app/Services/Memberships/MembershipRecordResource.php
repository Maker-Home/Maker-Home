<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\MembershipPlanChanges\ChangeMembershipPlan;
use App\Http\Controllers\Api\Memberships\CancelMembership;
use App\Http\Controllers\Api\Memberships\ReadMembership;
use App\Http\Resources\Memberships\Membership as MembershipResource;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Ledger\Ledger;
use App\Services\People\UnmergedPeople;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;
use App\Support\Audit\RecordGone;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;

/**
 * A membership as its read gives it to the caller, built again under the locks its writes take, in the
 * ledger's one order ({@see Ledger}), for the check of a write's `If-Match`
 * (docs/design.md API-26, MEM-6, MEM-9, PAY-26): what {@see ReadMembership} answers, and nothing to a caller
 * the read's permission does not reach for that membership ({@see ReadPermission}), who so drew no version.
 *
 * The check is the first act of the write's transaction, so it takes the rows its writers take, in their
 * order: the people first, then the membership, the order a merge takes them in. Its holder is held as the
 * person written about and the caller's own person beside them, as a cancellation, its taking back and an end
 * hold them, through {@see UnmergedPeople::hold()} in row-key order; then the membership's row `FOR UPDATE`,
 * the lock every write of it takes, an extension of its grace and a change of how it renews among them, which
 * take no person. For a change of its plan, the write the request's route is ({@see ChangeMembershipPlan}), it
 * takes what that change takes before any row ({@see MembershipPlanChanges::holdToChange()}): the payer's
 * payment-methods lock and the ledger locks, then the people, then the membership. For a cancel
 * ({@see CancelMembership}) of one whose first term waits, it takes the ledger locks of that term's payers first
 * ({@see FirstTermStarts::holdToCancel()}), since the cancel gives the term's payment back (MEM-24). Either way
 * the record is the membership, so the tag is the one its read gives.
 */
final readonly class MembershipRecordResource implements PathRecordResource
{
    /** The path parameter that names a membership. */
    public const string PARAMETER = 'membershipId';

    /**
     * @param  MembershipService  $memberships  The read's view of the membership.
     * @param  MembershipPlanChanges  $changes  The locks a change of plan takes.
     * @param  UnmergedPeople  $people  The people part's one lock of people's rows, in their key order.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the read declares.
     * @param  Request  $request  The write's request, whose route says whether it is a change of plan or a cancel.
     * @param  FirstTermStarts  $firstTerms  The ledger locks a cancel takes while the first term waits.
     */
    public function __construct(
        private MembershipService $memberships,
        private MembershipPlanChanges $changes,
        private UnmergedPeople $people,
        private ReadPermission $reads,
        private Request $request,
        private FirstTermStarts $firstTerms,
    ) {}

    /**
     * Take the membership's locks, and answer it as its read would; nothing where the read would refuse.
     *
     * @param  ResolvedPath  $path  The path's records, the membership among them.
     * @param  Caller  $caller  Who is calling.
     *
     * @throws RecordGone When a person was merged, or the membership moved to another person meanwhile.
     * @throws \RuntimeException When another write holds a ledger lock past the wait.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?MembershipResource
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof Membership || ! $this->reads->isGrantedFor($caller, ReadMembership::class, $named)) {
            return null;
        }
        $route = $this->request->route();
        $toChangePlan = $route instanceof Route && $route->getControllerClass() === ChangeMembershipPlan::class;
        if ($route instanceof Route && $route->getControllerClass() === CancelMembership::class) {
            // A cancel while the first term waits gives its payment back, so the ledger's locks come first (MEM-24).
            $this->firstTerms->holdToCancel($named);
        }
        $locked = $toChangePlan ? $this->changes->holdToChange($named) : $this->held($named, $caller);

        return MembershipResource::of($this->memberships->views([$locked])[0]);
    }

    /**
     * The membership's holder and the caller's own person held, then its row locked.
     *
     * @param  Membership  $membership  The membership the path names.
     * @param  Caller  $caller  Who is calling.
     *
     * @throws RecordGone When a person was merged, or the membership moved to another person meanwhile.
     */
    private function held(Membership $membership, Caller $caller): Membership
    {
        $holderId = Membership::query()->whereKey($membership->id)->value('person_id');
        $holder = Person::query()->whereKey($holderId)->firstOrFail();
        $own = $caller->personId === null || $caller->personId->value === $holder->public_id ? null : Person::query()->where('public_id', $caller->personId->value)->first();
        $this->people->hold($holder, ...($own === null ? [] : [$own]));
        $stored = Membership::query()->whereKey($membership->id)->lockForUpdate()->firstOrFail();
        if ($stored->person_id !== $holder->id) {
            throw new RecordGone('The membership was moved to another person while it was being changed.');
        }

        return $stored;
    }
}
