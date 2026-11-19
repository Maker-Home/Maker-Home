<?php

declare(strict_types=1);

namespace App\Services\InstructorApplications;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\InstructorApplications\InstructorApplication;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The instructor applications' references to people, for a merge (docs/design.md MEM-14): an application
 * names the person who applied and who ended it, and each moves to the person kept. Where both records
 * hold an open application for one course, the later of the two is first ended as withdrawn, so the
 * person kept holds one. While the migration that adds the applications is pending, there is none to move.
 */
final readonly class InstructorApplicationReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  InstructorApplications  $applications  Ends the later of two applications.
     * @param  InstructorApplicationTables  $tables  Whether the applications are kept yet.
     */
    public function __construct(private InstructorApplications $applications, private InstructorApplicationTables $tables) {}

    /**
     * A merge is never refused for an instructor application.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * End the later of two open applications for one course, then move each column that names the person
     * merged.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        if (! $this->tables->areThere()) {
            return;
        }
        $this->applications->beforeMerge($merge->from, $merge->to);
        foreach (InstructorApplication::PERSON_COLUMNS as $column) {
            foreach (InstructorApplication::query()->where($column, $merge->from->id)->orderBy('id')->get() as $application) {
                $application->movePerson($column, $merge->from->id, $merge->to->id);
            }
        }
    }
}
