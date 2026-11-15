<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Claims;

use App\Http\Resources\Claims\ClaimStateEntry;
use App\Models\People\Person;
use App\Services\Claims\ClaimInvitations;
use App\Support\Refusal;

/**
 * Send one person the link that claims their record (docs/design.md MIG-4, W-72): the invitation is
 * written and its job pushed in the operation's transaction, and the worker sends it after it answers,
 * so the answer is 202, with where the person stands now. A person the caller may not be given is not
 * found. A person who signs in already, holds a link that still works or one on its way, or is held back
 * is refused, with words that say which and what to do.
 */
final readonly class SendClaimInvitation
{
    /**
     * @param  ClaimInvitations  $invitations  Invites.
     */
    public function __construct(private ClaimInvitations $invitations) {}

    /**
     * Invite them.
     *
     * @param  Person  $personId  The person the path names.
     * @return ClaimStateEntry|Refusal A refusal with code `claimInvitationRefused`.
     */
    public function __invoke(Person $personId): ClaimStateEntry|Refusal
    {
        $invited = $this->invitations->invite($personId);
        if ($invited instanceof Refusal) {
            return $invited;
        }

        return ClaimStateEntry::of($this->invitations->state($personId));
    }
}
