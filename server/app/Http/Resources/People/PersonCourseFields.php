<?php

declare(strict_types=1);

namespace App\Http\Resources\People;

use App\Contracts\Permissions\CourseFieldDecider;
use App\Http\Resources\Courses\EditableField;
use App\Support\Courses\EditableFieldItem;
use App\Support\Permissions\CourseFieldAccess;

/**
 * Which of the fields a course lists the caller may set for the person now, as the person's read answers
 * it for the course it names (docs/design.md EVT-1, MEM-13): the one decider's answer
 * ({@see CourseFieldDecider::getSettableAccess()}), which the set through the course
 * asks again. It names fields and never their values.
 */
final readonly class PersonCourseFields
{
    /**
     * @param  string  $course  The course's id, as the read named it.
     * @param  list<EditableField>  $settable  The items of the course's list the caller may set for the person now, in the list's order; empty where the course names none they may set, or no course they may read.
     */
    public function __construct(
        public string $course,
        public array $settable,
    ) {}

    /**
     * The answer for a course named, as the decider answers it.
     *
     * @param  string  $course  The course's id, as named.
     * @param  CourseFieldAccess  $authorization  What the caller may set of the person through it.
     */
    public static function of(string $course, CourseFieldAccess $authorization): self
    {
        return new self($course, array_map(static fn (EditableFieldItem $item): EditableField => EditableField::of($item), $authorization->items));
    }
}
