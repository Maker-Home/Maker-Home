<?php

declare(strict_types=1);

namespace App\Http\Resources\Requirements;

use App\Enums\Requirements\CredentialAccepts;
use App\Enums\Requirements\RequirementType;
use App\Http\Resources\Documents\DocumentSummary;
use App\Support\Contract\Example;

/**
 * One thing a person must have before something is theirs, as its holder's answer names it (CERT-15):
 * its type, the agreement for an agreement, and which credential meets it for a credential.
 */
#[Example(['type' => 'agreement', 'accepts' => 'accessCard'])]
final readonly class Requirement
{
    /**
     * @param  RequirementType  $type  What it asks: an agreement the person is current in, an ID check on record, or a credential of theirs.
     * @param  ?DocumentSummary  $document  The agreement, at the version it stands at; null for any other type.
     * @param  ?CredentialAccepts  $accepts  Which credential meets it: an access card assigned to the person, a badge they enrolled that has been scanned and accepted, or either; null for any other type.
     */
    public function __construct(
        public RequirementType $type,
        public ?DocumentSummary $document,
        public ?CredentialAccepts $accepts,
    ) {}
}
