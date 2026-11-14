<?php

declare(strict_types=1);

namespace App\Support\FrontendProof;

use App\Contracts\Permissions\RecordOfPerson;
use App\Models\SignIn\FreshProof;

/**
 * A fresh proof as a path names it (docs/design.md SEC-10, SEC-59): the proof, and the person whose
 * sign-in session asked for it, whose record it is. So the step for records answers another person's
 * proof exactly as one that does not exist, and the proof's own flow decides the rest.
 */
final readonly class AskedProof implements RecordOfPerson
{
    /**
     * @param  FreshProof  $proof  The proof, as stored.
     * @param  int  $ownerKey  The row key of the person whose sign-in session asked for it.
     */
    public function __construct(
        public FreshProof $proof,
        private int $ownerKey,
    ) {}

    /**
     * The row key of the person whose sign-in session asked for the proof.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->ownerKey;
    }
}
