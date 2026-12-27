<?php

declare(strict_types=1);

namespace App\Http\Resources\Areas;

use App\Enums\Requirements\RequirementType;
use App\Http\Resources\Documents\DocumentSummary;
use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\References;

/**
 * One thing a person must have to be in an area or to use anything inside it, as an area's read or a tool's list
 * of requirements names it (ACC-30): its type, the agreement for an agreement, and the area that lists it.
 */
#[Example(['type' => 'agreement'])]
final readonly class AreaRequirement
{
    /**
     * @param  RequirementType  $type  What it asks: an agreement the person is current in, or an ID check on record.
     * @param  ?DocumentSummary  $document  The agreement, at the version it stands at; null for the ID check.
     * @param  ?Reference  $from  The area that lists it: in an area's read, an area above it, and null for the area's own; in a tool's list, always named, the tool's area, one above it, or for a tool in no area an area at the top.
     */
    public function __construct(
        public RequirementType $type,
        public ?DocumentSummary $document,
        #[References('area')] public ?Reference $from,
    ) {}
}
