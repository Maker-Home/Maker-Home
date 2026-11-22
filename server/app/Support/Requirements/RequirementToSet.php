<?php

declare(strict_types=1);

namespace App\Support\Requirements;

use App\Enums\Requirements\CredentialAccepts;
use App\Enums\Requirements\RequirementType;
use App\Models\Documents\Document;

/**
 * One requirement of a certification as a write sends it (docs/design.md CERT-15), checked already: its type,
 * the agreement for an agreement, and which credential meets it for a credential.
 */
final readonly class RequirementToSet
{
    /**
     * @param  RequirementType  $type  Its type.
     * @param  ?Document  $document  The agreement, found, signed and not retired, for an agreement; null for any other type.
     * @param  ?CredentialAccepts  $accepts  Which credential meets it, for a credential; null for any other type.
     */
    public function __construct(
        public RequirementType $type,
        public ?Document $document = null,
        public ?CredentialAccepts $accepts = null,
    ) {}
}
