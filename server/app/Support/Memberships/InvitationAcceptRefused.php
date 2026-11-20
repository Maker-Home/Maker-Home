<?php

declare(strict_types=1);

namespace App\Support\Memberships;

use App\Support\Refusal;

/**
 * An accept of an invitation to take a place on a plan was refused part way (docs/design.md MEM-2): thrown
 * inside the accept's own transaction once the person's own membership is being ended, so the end, the void
 * of what was left of its term and the refund's order are undone together, and caught by the invitations
 * part, which answers the refusal. It never leaves that part.
 */
final class InvitationAcceptRefused extends \RuntimeException
{
    /**
     * @param  Refusal  $refusal  What was refused.
     */
    public function __construct(public readonly Refusal $refusal)
    {
        parent::__construct($refusal->devMessage);
    }
}
