<?php

declare(strict_types=1);

namespace App\Support\Requirements;

use App\Http\Resources\Reference;
use App\Http\Resources\Requirements\PersonRequirement;

/**
 * What some certifications require of one person, read whole before a page of it is cut (CERT-15, MEM-22): the
 * person, the certifications read, and each requirement with whether the person meets it now.
 */
final readonly class PersonRequirementsRead
{
    /**
     * @param  Reference  $person  The person.
     * @param  list<Reference>  $certifications  The certifications read, in order.
     * @param  list<PersonRequirement>  $requirements  Each requirement, in order.
     */
    public function __construct(
        public Reference $person,
        public array $certifications,
        public array $requirements,
    ) {}
}
