<?php

declare(strict_types=1);

namespace App\Http\Resources\Requirements;

use App\Contracts\PersonRecordResource;
use App\Http\Resources\Reference;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * One page of what some certifications require of one person (CERT-15, MEM-22, API-5): each requirement with
 * whether the person meets it now, and beside every page the person and the certifications read. Named by the
 * caller, each certification's requirements come under it, in the order named, for a caller who may grant each to
 * that person. Read for the onboarding tool, the certifications are those it grants, and each requirement comes
 * once, for a caller who may act on the person in one of its steps.
 */
#[Example(['nextCursor' => null, 'previousCursor' => null])]
final readonly class PersonRequirementList implements PersonRecordResource
{
    /**
     * @param  Reference  $person  The person.
     * @param  list<Reference>  $certifications  The certifications read, in order: those named, or those the onboarding tool grants; empty where it grants none.
     * @param  list<PersonRequirement>  $items  The requirements, each with what it comes from and whether the person meets it now; empty where nothing asked for requires anything.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     * @param  ?string  $previousCursor  The cursor of the page before; null on the first page.
     * @param  ?int  $totalSize  How many requirements the list holds; left out unless `returnTotalSize` is sent.
     * @param  ?bool  $totalSizeIsMore  Whether the count stopped short and the list holds more; given with `totalSize`.
     */
    public function __construct(
        #[AlwaysPresent] #[References('person')] public Reference $person,
        #[AlwaysPresent] #[References('certification')] public array $certifications,
        #[AlwaysPresent] public array $items,
        #[AlwaysPresent] public ?string $nextCursor,
        #[AlwaysPresent] public ?string $previousCursor,
        public ?int $totalSize,
        public ?bool $totalSizeIsMore,
    ) {}

    /**
     * The person whose requirements these are.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->person->id;
    }
}
