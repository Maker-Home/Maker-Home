<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\Authorizer;
use App\Contracts\Includes\GrantedToSome;
use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Memberships\MembershipInclude;
use App\Http\Resources\Memberships\MembershipInvitation;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\PublicId;
use App\Support\Refusal;

/**
 * A membership's invitations as an include of its read (API-25, MEM-2): the first page of the list of the
 * invitations to take a place on its plan that are pending, declined or run out, the latest sent to each address,
 * the oldest first, ten to a page, which listMembershipInvitations goes on from. Both build their page here, so a
 * page and its cursor are the same wherever they are read.
 */
final readonly class MembershipInvitationsInclude implements GrantedToSome, RecordInclude
{
    /** How many invitations the include holds. */
    public const int SIZE = 10;

    /** The most statements a page is read in. */
    private const int STATEMENTS = 40;

    /**
     * @param  MembershipService  $memberships  The membership as read, its invitations with it.
     * @param  CursorPager  $pager  Pages the invitations.
     * @param  Authorizer  $authorizer  Whether the caller is shown the account class of the person the membership names.
     */
    public function __construct(
        private Authorizer $authorizer,
        private MembershipService $memberships,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the membership's invitations, the oldest first.
     *
     * @return Page<MembershipInvitation>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Membership $membership, PageRequest $page): Page|Refusal
    {
        $invitations = array_map(MembershipInvitation::of(...), $this->memberships->views([$membership])[0]->invitations);

        return $this->pager->slice($invitations, $page, static fn (MembershipInvitation $invitation): string => $invitation->id->value, boundTo: 'membershipInvitations:'.$membership->public_id);
    }

    /**
     * Its name: invitations.
     */
    #[\Override]
    public function name(): MembershipInclude
    {
        return MembershipInclude::Invitations;
    }

    /**
     * Its list's permission, to add people to the plan, and its mine twin.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MembersMembershipAddPerson, Permission::MembersMembershipMineAddPerson];
    }

    /**
     * It asks no reauthentication, as the list asks none.
     */
    #[\Override]
    public function reauthentication(): Reauthentication
    {
        return Reauthentication::None;
    }

    /**
     * The list's own scopes.
     *
     * @return non-empty-list<TokenScope>
     */
    #[\Override]
    public function scopes(): array
    {
        return [TokenScope::Everything];
    }

    /**
     * None: its record is no person's, and whether the caller is shown the class of the person it names is asked of
     * them alone ({@see isGrantedTo()}).
     */
    #[\Override]
    public function getVisibilityClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * The statements the membership is read in, its plan's people and invitations with it.
     */
    #[\Override]
    public function statements(): int
    {
        return self::STATEMENTS;
    }

    /**
     * The list that goes on from its cursor.
     */
    #[\Override]
    public function getListOperationId(): string
    {
        return 'listMembershipInvitations';
    }

    /**
     * Ten, as the plan's people are shown beside them.
     */
    #[\Override]
    public function size(): int
    {
        return self::SIZE;
    }

    /**
     * None: it is a list.
     */
    #[\Override]
    public function resource(): ?string
    {
        return null;
    }

    /**
     * Only to a caller shown the account class of the person the membership names, as its list asks.
     *
     * @param  object  $record  The membership, a {@see Membership}.
     */
    #[\Override]
    public function isGrantedTo(object $record, Caller $caller): bool
    {
        return $record instanceof Membership && $this->shows($record, $caller);
    }

    /**
     * Whether the caller is shown the account class of the person the membership names, which its list asks of each caller.
     */
    public function shows(Membership $record, Caller $caller): bool
    {
        $personId = PublicId::fromText((string) Person::query()->whereKey($record->person_id)->value('public_id'));

        return $personId instanceof PublicId && in_array(VisibilityClass::Account, $this->authorizer->visibleClasses($caller, $personId), true);
    }

    /**
     * The first page of the membership's invitations, with the list's total.
     *
     * @param  object  $record  The membership, a {@see Membership}.
     * @return Page<MembershipInvitation>|Refusal
     *
     * @throws \LogicException When the record is not a membership.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): Page|Refusal
    {
        if (! $record instanceof Membership) {
            throw new \LogicException('The invitations are an include of a membership.');
        }

        return $this->page($record, new PageRequest(null, self::SIZE, returnTotalSize: true));
    }
}
