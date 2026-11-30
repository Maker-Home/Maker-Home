<?php

declare(strict_types=1);

namespace App\Http\Resources\Requirements;

use App\Contracts\PersonRecordAnswer;
use App\Http\Resources\Reference;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * What some certifications require of one person (docs/design.md CERT-15, MEM-22): the person, the certifications
 * read, and each requirement of them with whether the person meets it now. Named by the caller, each certification's
 * requirements come under it, in the order named, for a caller who may grant each to that person. Read for the
 * onboarding tool, the certifications are those it grants, and each requirement comes once, for a caller who may
 * act on the person in one of its steps. They are few, so they come whole, in one answer. It is the person's own
 * record, so a key's read of it is a read of personal data.
 */
final readonly class PersonRequirementList implements PersonRecordAnswer
{
    /**
     * @param  Reference  $person  The person.
     * @param  list<Reference>  $certifications  The certifications read, in order: those named, or those the onboarding tool grants; empty where it grants none.
     * @param  list<PersonRequirement>  $items  Each requirement, with what it comes from and whether the person meets it now; empty where nothing asked for requires anything.
     */
    public function __construct(
        #[AlwaysPresent] #[References('person')] public Reference $person,
        #[AlwaysPresent] #[References('certification')] public array $certifications,
        #[AlwaysPresent] #[Derived] public array $items,
    ) {}

    /**
     * The person whose requirements these are.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->person->id;
    }
}
