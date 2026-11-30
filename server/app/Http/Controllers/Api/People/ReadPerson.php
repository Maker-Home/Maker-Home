<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\CourseFieldDecider;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Requests\People\ReadPersonRequest;
use App\Http\Resources\People\Person;
use App\Http\Resources\People\PersonCourseFields;
use App\Models\People\Person as PersonRecord;
use App\Services\Audit\SensitiveReads;
use App\Services\Courses\Courses;
use App\Services\Includes\IncludeReader;
use App\Services\People\PersonViews;
use App\Support\Api\Caller;
use App\Support\Permissions\CourseFieldReach;

/**
 * Read one person (docs/design.md SEC-10, PRM-15, ADM-2, AUD-2): one operation for every caller. Who
 * reaches the record is the permission function's, by the caller's roles or their relationship to the
 * person; the answer carries only the fields whose visibility class the caller may see.
 *
 * A caller who sees any of the person's fields by a role or a key's grant, and not as the person or
 * through a relationship to them that shows that field's class ({@see VisibilityClass::seenThrough()}),
 * is opening another person's record, and that reading is recorded in the audit trail as a sensitive
 * read (AUD-2). A person reading their own record never is.
 *
 * A caller names in `include` what to give beside the record (API-25, R577, R579): a person's messages,
 * their agreements and the people they look like, each the first page of its own list, which goes on
 * from the page's `nextCursor`. The answer then carries `included`, `includable` and `includeWaiting`.
 * An include the caller may not be given is left out, and the call is never refused for it. A call with
 * includes is one call against the limit, and the reading it records names the includes given. Without
 * `include` the person alone is answered, at the read's own cost.
 *
 * A caller names in `course` a course whose fields they would set (EVT-1, MEM-13): the answer then carries
 * `courseFields`, which of the fields it lists they may set for the person now, as the one decider answers
 * it ({@see CourseFieldDecider::settableThrough()}), the answer the set through the course keeps to. A
 * course not on record answers none, as one they may set nothing through does. Without `course` it is
 * null and costs nothing.
 */
final readonly class ReadPerson
{
    /**
     * @param  PersonViews  $views  Reads what the answer says.
     * @param  SensitiveReads  $readings  Whether the reading is recorded, and records it.
     * @param  PermissionAnswer  $permissions  Which of the person's classes the caller sees.
     * @param  IncludeReader  $includes  Gives the includes named.
     * @param  CourseFieldDecider  $courseFields  Which of a course's fields the caller may set for the person.
     * @param  Courses  $courses  The course named.
     */
    public function __construct(
        private PersonViews $views,
        private SensitiveReads $readings,
        private PermissionAnswer $permissions,
        private IncludeReader $includes,
        private CourseFieldDecider $courseFields,
        private Courses $courses,
    ) {}

    /**
     * The person.
     *
     * @param  ReadPersonRequest  $request  The includes and the course named, and the caller.
     * @param  PersonRecord  $personId  The person the path named.
     */
    public function __invoke(ReadPersonRequest $request, PersonRecord $personId): Person
    {
        $caller = Caller::of($request);
        $id = $personId->publicId();
        $included = $request->sentInclude() ? $this->includes->read($caller, $personId, $id, $request->includes()) : null;
        // The view and the course's fields are worked out first: each notes the courses a listed field was reached through, which the reading then names.
        $view = $this->views->of($personId, $caller);
        $courseId = $request->course();
        $course = $courseId === null ? null : $this->courses->record($courseId);
        $courseFields = $courseId === null ? null : PersonCourseFields::of($courseId, $course === null ? CourseFieldReach::none() : $this->courseFields->settableThrough($caller, $personId, $course));
        $this->readings->record($caller, $personId, self::shown($this->permissions->visibleClasses($caller, $id), $view->seenBeyondClass), $included?->givenNames() ?? []);

        return Person::of($view, $included, $courseFields);
    }

    /**
     * The classes the answer shows of the person: those the caller sees, with the class of each private
     * field given beyond them, such as a field a course the caller teaches the person in lists, so that a
     * reading of a private field is recorded however it was given.
     *
     * @param  list<VisibilityClass>  $seen  The classes the caller sees of the person.
     * @param  list<string>  $beyond  The fields given beyond those classes, by the answer's property name.
     * @return list<VisibilityClass>
     */
    private static function shown(array $seen, array $beyond): array
    {
        foreach ($beyond as $field) {
            $class = match ($field) {
                'dateOfBirth' => VisibilityClass::Age,
                'privatePhoto', 'hasPhoto', 'photoKeptAt' => VisibilityClass::PrivatePhoto,
                'adminFields' => VisibilityClass::Admin,
                default => VisibilityClass::Profile,
            };
            if (! in_array($class, $seen, true)) {
                $seen[] = $class;
            }
        }

        return $seen;
    }
}
