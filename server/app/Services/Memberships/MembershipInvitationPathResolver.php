<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\PathRecordResolver;
use App\Models\Memberships\MembershipInvitation;

/**
 * Resolves `membershipInvitationId` in a path to its invitation (docs/design.md SEC-10): whether the caller
 * may reach it, through the person its membership belongs to or as the one record a link's token was issued
 * for, is the permission function's, asked next.
 */
final readonly class MembershipInvitationPathResolver implements PathRecordResolver
{
    /**
     * @param  MembershipInvitations  $invitations  The invitations.
     */
    public function __construct(private MembershipInvitations $invitations) {}

    /**
     * The invitation an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?MembershipInvitation
    {
        return $this->invitations->find($value);
    }

    /**
     * None: its id is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}
