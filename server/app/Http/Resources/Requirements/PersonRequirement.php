<?php

declare(strict_types=1);

namespace App\Http\Resources\Requirements;

use App\Enums\Requirements\CredentialAccepts;
use App\Enums\Requirements\RequirementType;
use App\Http\Resources\Documents\DocumentSummary;
use App\Support\Contract\Derived;

/**
 * One requirement as it stands for one person (docs/design.md CERT-15): the requirement, as its holder's answer
 * names it, what it comes from, and whether the person meets it now, worked out from their records at each read.
 * Nothing of the record behind it is given.
 */
final readonly class PersonRequirement
{
    /**
     * @param  RequirementType  $type  What it asks: an agreement the person is current in, an ID check on record, or a credential of theirs.
     * @param  ?DocumentSummary  $document  The agreement, at the version it stands at; null for any other type.
     * @param  ?CredentialAccepts  $accepts  Which credential meets it: an access card assigned to the person, a badge they enrolled that has been scanned and accepted, or either; null for any other type.
     * @param  bool  $met  Whether the person meets it now.
     * @param  RequirementFrom  $from  What it comes from.
     */
    public function __construct(
        public RequirementType $type,
        public ?DocumentSummary $document,
        public ?CredentialAccepts $accepts,
        #[Derived] public bool $met,
        public RequirementFrom $from,
    ) {}

    /**
     * The requirement as it stands for a person.
     *
     * @param  Requirement  $requirement  The requirement, as its holder's answer names it.
     * @param  bool  $met  Whether the person meets it now.
     * @param  RequirementFrom  $from  What it comes from.
     */
    public static function of(Requirement $requirement, bool $met, RequirementFrom $from): self
    {
        return new self($requirement->type, $requirement->document, $requirement->accepts, $met, $from);
    }
}
