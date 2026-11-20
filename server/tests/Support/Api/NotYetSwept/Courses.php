<?php

declare(strict_types=1);

namespace Tests\Support\Api\NotYetSwept;

/**
 * The writes of the operations in `app/Http/Controllers/Api/Courses` that declare nothing yet of the record's
 * version tag, waiting for their sweep ({@see NotYetSweptTable}).
 */
final class Courses
{
    /** @var list<string> The operations, by id. */
    public const array OPERATIONS = [
        'addCourseInstructor',
        'changeCourse',
        'changeCourseInstructor',
        'changeCourseText',
        'createCourse',
        'removeCourseInstructor',
        'removeCoursePicture',
        'retireCourse',
        'setCoursePicture',
    ];
}
