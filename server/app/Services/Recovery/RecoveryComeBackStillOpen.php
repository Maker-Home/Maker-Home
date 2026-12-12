<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Contracts\Notifications\NotificationReason;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;

/**
 * The check that a come-back message should still go (docs/design.md PAY-29, NTF-4): the membership the
 * case was for has ended, and the case is neither paid nor closed by an admin, so a member who came back,
 * or paid, is not asked again.
 */
final readonly class RecoveryComeBackStillOpen implements NotificationReason
{
    /**
     * @param  RecoveryReader  $reader  Where the case stands.
     */
    public function __construct(private RecoveryReader $reader) {}

    /**
     * Whether the membership has ended with the case still owed.
     *
     * @param  NotificationEntry  $entry  The notice.
     * @param  NotificationTarget  $target  The recipient, with the case's id among the values.
     */
    #[\Override]
    public function isStillValid(NotificationEntry $entry, NotificationTarget $target): bool
    {
        $case = $this->reader->find($target->parameters['caseId'] ?? '');

        return $case !== null && $this->reader->awaitsComeBack($case);
    }
}
