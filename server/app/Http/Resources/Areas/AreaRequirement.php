<?php

declare(strict_types=1);

namespace App\Http\Resources\Areas;

use App\Enums\Requirements\RequirementType;
use App\Http\Resources\Documents\DocumentSummary;

/**
 * One thing a person must have to be in an area or to use anything inside it, as the area's read names it
 * (docs/design.md ACC-30): its type, the agreement for an agreement, and the area above that lists it.
 */
final readonly class AreaRequirement
{
    /**
     * @param  RequirementType  $type  What it asks: an agreement the person is current in, or an ID check on record.
     * @param  ?DocumentSummary  $document  The agreement, at the version it stands at; null for the ID check.
     * @param  ?AreaSummary  $from  The area above that lists it; null for the area's own.
     */
    public function __construct(
        public RequirementType $type,
        public ?DocumentSummary $document,
        public ?AreaSummary $from,
    ) {}
}
