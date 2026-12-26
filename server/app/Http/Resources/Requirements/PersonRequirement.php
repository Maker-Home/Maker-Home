<?php

declare(strict_types=1);

namespace App\Http\Resources\Requirements;

use App\Enums\Requirements\CredentialAccepts;
use App\Enums\Requirements\RequirementType;
use App\Http\Resources\Documents\DocumentSummary;
use App\Http\Resources\Reference;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\References;

/**
 * One requirement as it stands for one person (CERT-15, ACC-30, MEM-22): the certifications whose
 * joined lists it is of, the requirement, as its holder's answer names it, what it comes from, the certification or
 * an area, and whether the person meets it now, worked out from their records at each read. Nothing of the record
 * behind it is given, and whether it is met is not given to an onboarding tool's caller who may not act on its step
 * and reads the person only through a program.
 */
#[Example(['type' => 'agreement', 'accepts' => null, 'met' => true])]
final readonly class PersonRequirement
{
    /**
     * @param  Reference  $certification  The certification whose joined list it is of: one an area lists, asked of two certifications, is given under each; read for the onboarding tool, where each requirement is given once, the first of them.
     * @param  list<Reference>  $certifications  Every certification read whose joined list holds it, in the order read: the one certification where each is given under each.
     * @param  RequirementType  $type  What it asks: an agreement the person is current in, an ID check on record, or a credential of theirs.
     * @param  ?DocumentSummary  $document  The agreement, at the version it stands at; null for any other type.
     * @param  ?CredentialAccepts  $accepts  Which credential meets it: an access card assigned to the person, a badge they enrolled that has been scanned and accepted, or either; null for any other type.
     * @param  ?bool  $met  Whether the person meets it now; null where the read is the onboarding tool's and its caller, who reaches the person only through a program, may not act on this requirement's step.
     * @param  RequirementFrom  $from  What it comes from: the certification, or the area that lists it.
     */
    public function __construct(
        #[References('certification')] public Reference $certification,
        #[References('certification')] public array $certifications,
        public RequirementType $type,
        public ?DocumentSummary $document,
        public ?CredentialAccepts $accepts,
        #[Derived] public ?bool $met,
        public RequirementFrom $from,
    ) {}

    /**
     * The requirement as it stands for a person.
     *
     * @param  non-empty-list<Reference>  $certifications  The certifications whose joined lists hold it, in the order read.
     * @param  Requirement  $requirement  The requirement, as its holder's answer names it.
     * @param  ?bool  $met  Whether the person meets it now; null where it is not given.
     * @param  RequirementFrom  $from  What it comes from.
     */
    public static function of(array $certifications, Requirement $requirement, ?bool $met, RequirementFrom $from): self
    {
        return new self($certifications[0], $certifications, $requirement->type, $requirement->document, $requirement->accepts, $met, $from);
    }
}
