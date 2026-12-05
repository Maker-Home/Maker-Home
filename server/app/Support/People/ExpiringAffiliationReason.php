<?php

declare(strict_types=1);

namespace App\Support\People;

use App\Contracts\Notifications\NotificationReason;
use App\Services\People\Affiliations;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;

/**
 * Whether an affiliation for a lower price announced as running out still holds (docs/design.md MEM-23, NTF-4):
 * an affiliation ended meanwhile, or run out already, tells nothing.
 */
final readonly class ExpiringAffiliationReason implements NotificationReason
{
    /**
     * @param  Affiliations  $affiliations  The affiliation, and whether it holds.
     */
    public function __construct(private Affiliations $affiliations) {}

    /**
     * Whether the affiliation still holds today.
     *
     * @param  NotificationEntry  $entry  The notice.
     * @param  NotificationTarget  $target  Its values, the affiliation's id among them.
     */
    #[\Override]
    public function stillHolds(NotificationEntry $entry, NotificationTarget $target): bool
    {
        $affiliation = $this->affiliations->find($target->parameters['subjectId'] ?? '');

        return $affiliation !== null && Affiliations::holds($affiliation, $this->affiliations->today());
    }
}
