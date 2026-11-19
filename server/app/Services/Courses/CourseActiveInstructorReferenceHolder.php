<?php

declare(strict_types=1);

namespace App\Services\Courses;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\Courses\CourseActiveInstructor;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * Who is active for each course, as a holder of references to people (docs/design.md MEM-14, CERT-11): a
 * merge moves each course the person merged is active for to the person kept, and removes the row where
 * the person kept is active for that course already. While the migration that adds the table is pending,
 * there is nothing to move.
 */
final readonly class CourseActiveInstructorReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  CourseActiveInstructorsTable  $table  Whether the table is there yet.
     */
    public function __construct(private CourseActiveInstructorsTable $table) {}

    /**
     * Nothing of who is active for a course stands in a merge's way.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move each row of the person merged to the person kept, through the audit path, or remove it where
     * the person kept is active for that course already.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        if (! $this->table->isThere()) {
            return;
        }
        $kept = array_map(intval(...), CourseActiveInstructor::query()->where('person_id', $merge->to->id)->pluck('course_id')->all());
        foreach (CourseActiveInstructor::query()->where('person_id', $merge->from->id)->orderBy('id')->get()->all() as $row) {
            if (in_array($row->course_id, $kept, true)) {
                $row->delete();

                continue;
            }
            $row->person_id = $merge->to->id;
            $row->save();
        }
    }
}
