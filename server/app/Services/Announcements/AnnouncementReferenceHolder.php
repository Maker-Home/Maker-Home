<?php

declare(strict_types=1);

namespace App\Services\Announcements;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\Announcements\Announcement;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The announcements part's references to people, for a merge (docs/design.md MEM-14): who posted an
 * announcement moves to the person kept, through the audit path. Nothing refuses a merge.
 */
final readonly class AnnouncementReferenceHolder implements PersonReferenceHolder
{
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
     * Move who posted each announcement.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        foreach (Announcement::query()->where('posted_by_person_id', $merge->from->id)->orderBy('id')->lockForUpdate()->get() as $announcement) {
            $announcement->posted_by_person_id = $merge->to->id;
            $announcement->save();
        }
    }
}
