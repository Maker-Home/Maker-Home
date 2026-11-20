<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\Access\AccessRecord;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The access part's references to people, for a merge (docs/design.md MEM-14): each record of a check
 * names the person the credential belonged to, and each tool session the person it is for, and both move
 * to the person kept. A record and a session are never removed, so a merge refuses nothing and removes
 * nothing.
 */
final readonly class AccessReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  ToolSessions  $sessions  Moves the sessions.
     */
    public function __construct(private ToolSessions $sessions) {}

    /**
     * Nothing of access stands in a merge's way.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move the person each record and each tool session names to the person kept.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        foreach (AccessRecord::personColumns() as $column) {
            foreach (AccessRecord::query()->where($column, $merge->from->id)->orderBy('id')->get() as $record) {
                $record->movePersonReference($column, $merge);
            }
        }
        $this->sessions->moveReferences($merge);
    }
}
