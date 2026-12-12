<?php

declare(strict_types=1);

namespace App\Support\Billing;

use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\Notifications\NotificationReason;
use App\Services\Billing\MembershipDueItems;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;

/**
 * Whether a yearly renewal that was announced still falls on its day (docs/design.md PAY-20, NTF-4): the
 * membership is still next charged its price then, as things stand when the notice is sent, past any free
 * months it has left (PAY-73). One canceled, ended, moved to another biller, paid for or given a free month
 * meanwhile tells nothing.
 */
final readonly class RenewalComingReason implements NotificationReason
{
    /**
     * @param  MembershipRepository  $memberships  The membership.
     * @param  MembershipDueItems  $due  When it renews.
     */
    public function __construct(
        private MembershipRepository $memberships,
        private MembershipDueItems $due,
    ) {}

    /**
     * Whether it still renews on the day the notice names.
     *
     * @param  NotificationEntry  $entry  The notice.
     * @param  NotificationTarget  $target  Its values, the membership's id and the day among them.
     */
    #[\Override]
    public function isStillValid(NotificationEntry $entry, NotificationTarget $target): bool
    {
        $membership = $this->memberships->find($target->parameters['subjectId'] ?? '');

        return $membership !== null && $this->due->nextChargedOf($membership) === ($target->parameters['renewsOn'] ?? null);
    }
}
