<?php

declare(strict_types=1);

namespace App\Support\People;

use App\Contracts\Notifications\NotificationReason;
use App\Services\People\Proofs;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;

/**
 * Whether a proof for a lower price announced as running out still holds (docs/design.md MEM-23, NTF-4):
 * a proof ended meanwhile, or run out already, tells nothing.
 */
final readonly class ExpiringProofReason implements NotificationReason
{
    /**
     * @param  Proofs  $proofs  The proof, and whether it holds.
     */
    public function __construct(private Proofs $proofs) {}

    /**
     * Whether the proof still holds today.
     *
     * @param  NotificationEntry  $entry  The notice.
     * @param  NotificationTarget  $target  Its values, the proof's id among them.
     */
    #[\Override]
    public function stillHolds(NotificationEntry $entry, NotificationTarget $target): bool
    {
        $proof = $this->proofs->find($target->parameters['subjectId'] ?? '');

        return $proof !== null && Proofs::holds($proof, $this->proofs->today());
    }
}
