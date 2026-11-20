<?php

declare(strict_types=1);

namespace App\Services\Courses;

use App\Contracts\PathRecordAnswer;
use App\Http\Controllers\Api\Courses\ReadCourse;
use App\Http\Resources\Courses\Course as CourseAnswer;
use App\Models\Courses\Course;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;
use App\Support\Courses\CourseForAudience;

/**
 * A course as its read gives it to the caller, built again under its row's lock, for the check of a write's
 * `If-Match` (docs/design.md API-26, EVT-1, EVT-17): what {@see ReadCourse} answers, and nothing to a caller
 * the read would refuse ({@see ReadPermission}): one without its permission, one outside the people a course
 * for members is for, and one who reaches only the courses they can come to, for a retired course. Such a
 * caller drew no version, and sets the course's lines apart with no tag.
 */
final readonly class CourseRecordAnswer implements PathRecordAnswer
{
    /** The path parameter that names a course. */
    public const string PARAMETER = 'courseId';

    /**
     * @param  CourseAnswers  $answers  The read's answer.
     * @param  ReadPermission  $reads  Whether the caller reaches the course by the permission the read declares.
     */
    public function __construct(
        private CourseAnswers $answers,
        private ReadPermission $reads,
    ) {}

    /**
     * Lock the course the path names, and answer it as its read would; nothing where the read would refuse
     * the caller.
     *
     * @param  ResolvedPath  $path  The path's records, the course among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndAnswer(ResolvedPath $path, Caller $caller): ?CourseAnswer
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if ((! $named instanceof Course && ! $named instanceof CourseForAudience) || ! $this->reads->holdsFor($caller, ReadCourse::class, $named)) {
            return null;
        }
        $locked = Course::query()->whereKey(CourseForAudience::courseOf($named)->id)->lockForUpdate()->first();

        return $locked === null ? null : $this->answers->course($locked, $caller);
    }
}
