<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Support\Certifications\IdentityCheckStep;

/**
 * A person's ID check step on the roster of a class whose course grants a certification that requires an
 * ID check (docs/design.md CERT-15, MEM-18): whether their check is still needed before they are marked
 * completed, when their latest was made, and whether they have an orientation photo on record, which an
 * instructor takes at the same step only where there is none (MEM-13). It says nothing more of a check: not
 * the type of document, and not who checked it; and nothing more of the photo.
 */
final readonly class RegistrantIdentityCheck
{
    /**
     * @param  bool  $needed  Whether their ID must still be checked before they are marked as having earned what the class grants: no check is on record, and they do not hold it already to renew.
     * @param  ?\DateTimeInterface  $checkedAt  When their latest ID check was made; null for none. A check on record holds for good.
     * @param  bool  $hasOrientationPhoto  Whether they have an orientation photo on record.
     */
    public function __construct(
        public bool $needed,
        public ?\DateTimeInterface $checkedAt,
        public bool $hasOrientationPhoto,
    ) {}

    /**
     * The answer for a step.
     *
     * @param  IdentityCheckStep  $step  The step.
     * @param  bool  $hasOrientationPhoto  Whether the person has an orientation photo on record.
     */
    public static function of(IdentityCheckStep $step, bool $hasOrientationPhoto): self
    {
        return new self($step->needed, $step->checkedAt, $hasOrientationPhoto);
    }
}
