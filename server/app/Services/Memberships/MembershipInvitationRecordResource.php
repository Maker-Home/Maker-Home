<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\Authorizer;
use App\Contracts\PathRecordResource;
use App\Enums\Catalogue\Permission;
use App\Http\Controllers\Api\MembershipInvitations\ReadMembershipInvitation;
use App\Http\Controllers\Api\Memberships\ReadMembership;
use App\Http\Resources\Memberships\Membership as MembershipResource;
use App\Http\Resources\Memberships\MembershipInvitation as InvitationResource;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipInvitation;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;
use App\Support\Audit\RecordGone;

/**
 * An invitation to take a place on a plan, as the caller was given it, built again under the locks its
 * writes take ({@see MembershipInvitations::holdToChange()}), for the check of a write's `If-Match`
 * (docs/design.md API-26, MEM-2): the ledger locks of the plan's payer and of the person who signs in with its
 * address, those people and the caller's own, then the membership's row, under which every write of its
 * invitations is made.
 *
 * Two reads give it: its own link reads it alone ({@see ReadMembershipInvitation}), and the plan's payer, or an
 * admin acting for them, is given it among the membership's invitations ({@see MembershipResource::$invitations})
 * while it is listed there. Both give the same fields to the tag, since what differs, the person's own
 * membership the link names, is worked out at each read. Nothing to a caller given it by neither, who so drew
 * no version, as for one canceled, which neither gives any more.
 */
final readonly class MembershipInvitationRecordResource implements PathRecordResource
{
    /** The path parameter that names an invitation. */
    public const string PARAMETER = 'membershipInvitationId';

    /**
     * @param  MembershipInvitations  $invitations  The locks, and the link's read's view.
     * @param  MembershipService  $memberships  The membership's read's view, its invitations among it.
     * @param  ReadPermission  $reads  Whether the caller holds the permission a read declares.
     * @param  Authorizer  $permissions  Whether the caller is given a membership's invitations.
     */
    public function __construct(
        private MembershipInvitations $invitations,
        private MembershipService $memberships,
        private ReadPermission $reads,
        private Authorizer $permissions,
    ) {}

    /**
     * Take the invitation's locks, and answer it as the caller's read gives it: the link's read, or the
     * membership's, the one it lists; nothing to a caller given it by neither read.
     *
     * @param  ResolvedPath  $path  The path's records, the invitation among them.
     * @param  Caller  $caller  Who is calling.
     *
     * @throws RecordGone When a person was merged into another.
     * @throws \RuntimeException When another write holds a ledger lock for longer than the wait.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?InvitationResource
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof MembershipInvitation) {
            return null;
        }
        $byLink = $this->reads->isGrantedFor($caller, ReadMembershipInvitation::class, $named);
        $membership = Membership::query()->whereKey($named->membership_id)->first();
        if (! $byLink && ($membership === null || ! $this->givenWithMembership($caller, $membership))) {
            return null;
        }
        $own = $caller->personId === null ? null : Person::query()->where('public_id', $caller->personId->value)->first();
        $this->invitations->holdToChange($named, $own);
        if ($byLink) {
            return InvitationResource::of($this->invitations->view(MembershipInvitation::query()->whereKey($named->id)->firstOrFail(), true));
        }
        foreach (MembershipResource::of($this->memberships->views([$membership])[0])->invitations ?? [] as $listed) {
            if ($listed->id->value === $named->public_id) {
                return $listed;
            }
        }

        return null;
    }

    /**
     * Whether the caller is given a membership's invitations, as the membership's read gives them: to a
     * caller who reads the membership and may add people to its plan.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Membership  $membership  The invitation's membership.
     */
    private function givenWithMembership(Caller $caller, Membership $membership): bool
    {
        return ! $caller->isNobody()
            && $this->reads->isGrantedFor($caller, ReadMembership::class, $membership)
            && $this->permissions->checkRecord($caller, [Permission::MembersMembershipPersonCreate, Permission::MembersMembershipPersonMineCreate], $membership) === true;
    }
}
