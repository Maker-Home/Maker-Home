<?php

declare(strict_types=1);

namespace App\Support\Memberships;

use App\Enums\Memberships\MembershipStatus;
use App\Models\Memberships\Membership;

/**
 * A person's status at a moment (docs/design.md MEM-6, MEM-2, MEM-10): the best status among the
 * memberships that cover them, as holder or as one of the household a family membership covers, and
 * suspended whenever the person is, whatever those say, with that membership's paid-through day. A
 * person no membership covers stands nowhere: their status is none, and so are the membership and
 * the day. Beside it, each membership that covers them with its own status for them, as the best is
 * taken from, which the access decision reads to tell what each one's plan grants (ACC-2 step 4). Nothing
 * of it is stored (P6).
 */
final readonly class PersonStatus
{
    /**
     * @param  ?MembershipStatus  $status  The status; null for none.
     * @param  ?Membership  $membership  The membership it comes from; null for none, and for a suspended
     *                                   person no membership covers.
     * @param  ?string  $paidThrough  The last day that membership is paid for, `Y-m-d`, by its spans'
     *                                latest corrections and its end; null with no membership, or none
     *                                recorded.
     * @param  list<array{membership: Membership, status: MembershipStatus}>  $covering  Each membership that covers
     *                                                                                   the person, in the order of
     *                                                                                   its row key, with its status
     *                                                                                   for them: its own, its
     *                                                                                   holder's suspension left out,
     *                                                                                   and pending where a status
     *                                                                                   condition holds the person
     *                                                                                   for it. None for a person no
     *                                                                                   membership covers.
     * @param  bool  $firstTermWaits  Whether the person stands pending only because a membership that covers them has a paid first term that waits for a program (MEM-24), no status condition holding them for it.
     */
    public function __construct(
        public ?MembershipStatus $status,
        public ?Membership $membership,
        public ?string $paidThrough = null,
        public array $covering = [],
        public bool $firstTermWaits = false,
    ) {}

    /**
     * Whether the person is a member as events and classes count one (EVT-1, MEM-24): in good standing or in
     * grace, or pending only because a membership's paid first term waits for a program.
     */
    public function isSessionMember(): bool
    {
        return ($this->status?->isMember() ?? false) || $this->firstTermWaits;
    }

    /**
     * Whether no membership covers the person and they are not suspended.
     */
    public function isNone(): bool
    {
        return $this->status === null;
    }
}
