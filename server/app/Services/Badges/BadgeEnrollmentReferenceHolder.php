<?php

declare(strict_types=1);

namespace App\Services\Badges;

use App\Contracts\People\PersonReferenceHolder;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The enrollments' references to people, for a merge (docs/design.md MEM-14, ACC-28): each enrollment
 * names the person it is for. The merged person's enrollments are revoked, since their codes name the
 * merged person's id, and moved to the person kept, so the record they point at stays on file. A merge
 * refuses nothing and removes nothing.
 */
final readonly class BadgeEnrollmentReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  BadgeEnrollments  $enrollments  Revokes and moves the enrollments.
     */
    public function __construct(private BadgeEnrollments $enrollments) {}

    /**
     * Nothing of the enrollments stands in a merge's way.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Revoke the merged person's enrollments and move them to the person kept.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $this->enrollments->revokeAndMove($merge->from, $merge->to);
    }
}
