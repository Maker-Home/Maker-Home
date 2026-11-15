<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\People\PersonReferenceHolder;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The references to people of the codes that confirm phone numbers, for a merge (docs/design.md MEM-14,
 * SEC-14): the merged person's code is removed, since it was texted to that record's number and nobody
 * can answer it for the record kept, and the kept person's code stays. Nothing refuses a merge.
 */
final readonly class PhoneConfirmationReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  PhoneConfirmationCodes  $codes  The codes.
     */
    public function __construct(private PhoneConfirmationCodes $codes) {}

    /**
     * Nothing here refuses a merge.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Remove the merged person's code.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $this->codes->removeFor($merge->from->id);
    }
}
