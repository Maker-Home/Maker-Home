<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Contracts\People\PersonRelationships;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Support\Api\Caller;

/**
 * The one decider of whether a reading of a person's fields is recorded (docs/design.md AUD-2): another
 * person's record opened. It is recorded when the caller is not the person and at least one class shown
 * is one no relationship of the caller's to the person shows ({@see VisibilityClass::seenThrough()}), so
 * the caller reached it by a role or a key's grant. Every operation that shows a person's fields asks
 * here, given the caller, the person and the classes it shows, and records the reading as a sensitive
 * read in the request's transaction.
 */
final readonly class SensitiveReads
{
    /**
     * @param  PersonRelationships  $relationships  How the caller is related to the person.
     * @param  AuditPath  $audit  Records the reading.
     */
    public function __construct(
        private PersonRelationships $relationships,
        private AuditPath $audit,
    ) {}

    /**
     * Whether showing these classes of the person to the caller is a reading that is recorded.
     *
     * @param  Caller  $caller  Who reads.
     * @param  Person  $person  Whose fields.
     * @param  list<VisibilityClass>  $shown  The classes shown.
     */
    public function isRecorded(Caller $caller, Person $person, array $shown): bool
    {
        if ($shown === []) {
            return false;
        }
        $held = array_map(
            static fn (Relationship $relationship): string => $relationship->value,
            $caller->personId === null ? [] : $this->relationships->between($caller->personId, $person),
        );
        if (in_array(Relationship::Own->value, $held, true)) {
            return false;
        }
        foreach ($shown as $class) {
            if (array_intersect(array_map(static fn (Relationship $through): string => $through->value, $class->seenThrough()), $held) === []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Record the reading when it is one that is recorded: one sensitive read on the person, in the
     * request's transaction.
     *
     * @param  Caller  $caller  Who reads.
     * @param  Person  $person  Whose fields.
     * @param  list<VisibilityClass>  $shown  The classes shown.
     * @param  list<string>  $included  The names of the includes given beside the record (R579), which the entry names as one fact, `included`; none for a read that gave none.
     * @param  list<string>  $throughCourses  The public ids of the courses through which an instructor reached the person as their student, which the entry names as one fact, `throughCourses`; none for any other reading.
     * @return bool Whether it was recorded.
     */
    public function record(Caller $caller, Person $person, array $shown, array $included = [], array $throughCourses = []): bool
    {
        if (! $this->isRecorded($caller, $person, $shown)) {
            return false;
        }
        $facts = $included === [] ? [] : ['included' => implode(',', $included)];
        if ($throughCourses !== []) {
            $facts['throughCourses'] = implode(',', $throughCourses);
        }
        $this->audit->recordSensitiveRead($person, $facts);

        return true;
    }
}
