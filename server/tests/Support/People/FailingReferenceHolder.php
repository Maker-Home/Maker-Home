<?php

declare(strict_types=1);

namespace Tests\Support\People;

use App\Contracts\People\PersonReferenceHolder;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * A part whose references to people fail to move, for proving that a merge is one transaction: it
 * accepts the merge, then throws when asked to move, after every holder before it has moved its own.
 * It keeps the merge it was handed, so a test can read what a holder is told.
 */
final class FailingReferenceHolder implements PersonReferenceHolder
{
    /** The merge it was last asked about. */
    public ?PersonMerge $asked = null;

    /**
     * Accepts every merge.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        $this->asked = $merge;

        return null;
    }

    /**
     * Fails.
     *
     * @param  PersonMerge  $merge  The merge.
     *
     * @throws \RuntimeException Always.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        throw new \RuntimeException('The references could not be moved.');
    }
}
