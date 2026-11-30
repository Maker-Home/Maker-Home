<?php

declare(strict_types=1);

namespace App\Support\Recovery;

use App\Http\Resources\Reference;
use App\Models\People\Person;

/**
 * How admins follow a case through (docs/design.md PAY-26, R172), worked out when it is read and never
 * stored (P6): what comes next, when its link was last opened, when the newest message about it was
 * made, when a personal contact was last logged, and who holds it.
 */
final readonly class RecoveryFollowUp
{
    /**
     * @param  ?RecoveryNextStep  $nextStep  What comes next; null for a case that is not open, or with nothing to come.
     * @param  ?\DateTimeInterface  $linkOpenedAt  When a link of the case was last opened; null where none was.
     * @param  ?\DateTimeInterface  $lastMessageAt  When the newest message about the case was made; null where none was.
     * @param  ?\DateTimeInterface  $lastContactAt  When the newest note that records a contact was written; null where none was.
     * @param  ?Person  $heldBy  The admin who holds the case; null where no hold is in force, or a key holds it.
     * @param  ?Reference  $heldByKey  The integration key that holds the case; null where no hold is in force, or a person holds it.
     */
    public function __construct(
        public ?RecoveryNextStep $nextStep,
        public ?\DateTimeInterface $linkOpenedAt,
        public ?\DateTimeInterface $lastMessageAt,
        public ?\DateTimeInterface $lastContactAt,
        public ?Person $heldBy,
        public ?Reference $heldByKey = null,
    ) {}
}
