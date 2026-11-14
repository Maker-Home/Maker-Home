<?php

declare(strict_types=1);

namespace App\Services\PrintedCodes;

use App\Contracts\People\PersonReferenceHolder;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The printed codes' references to people, for a merge (docs/design.md MEM-14): each code names the person
 * it is for, and moves to the person kept, so it then resolves to them. A code is never removed, so a
 * merge refuses nothing and removes nothing.
 */
final readonly class PrintedCodeReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  PrintedCodes  $codes  Moves the codes.
     */
    public function __construct(private PrintedCodes $codes) {}

    /**
     * Nothing of printed codes stands in a merge's way.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move the merged person's codes to the person kept.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $this->codes->moveCodes($merge->from, $merge->to);
    }
}
