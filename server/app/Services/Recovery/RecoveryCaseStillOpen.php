<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Contracts\Notifications\NotificationReason;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;

/**
 * The check that a message about a case should still go (docs/design.md PAY-23, NTF-4): the case it names
 * is open and held by no admin, so a payment that put it right, an admin's closing and a hold each silence
 * every later message at once.
 */
final readonly class RecoveryCaseStillOpen implements NotificationReason
{
    /**
     * @param  RecoveryReader  $reader  Where the case stands.
     */
    public function __construct(private RecoveryReader $reader) {}

    /**
     * Whether the case the message names is still followed up.
     *
     * @param  NotificationEntry  $entry  The notice.
     * @param  NotificationTarget  $target  The recipient, with the case's id among the values.
     */
    #[\Override]
    public function isStillValid(NotificationEntry $entry, NotificationTarget $target): bool
    {
        $case = $this->reader->find($target->parameters['caseId'] ?? '');

        return $case !== null && $this->reader->isFollowedUp($case);
    }
}
