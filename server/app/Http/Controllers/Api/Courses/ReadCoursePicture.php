<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Courses;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Models\Courses\Course as CourseRecord;
use App\Services\Courses\CoursePictures;
use App\Support\Api\AnswerWithheld;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Courses\CourseForAudience;
use App\Support\Courses\CoursePictureInPath;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read a course's picture, as the file (docs/design.md EVT-1, EVT-38, SEC-17, POR-8): for anyone, a visitor
 * too, while the course is not retired, a course for members among them, since the list of courses shows a
 * visitor such a course by its name and its picture; a retired course's for whoever reads every course alone,
 * and to anyone else not found, as an id that names none. A picture since replaced or removed is not found, as one that
 * never was. Its bytes never change under its id. A class's page reads the same picture at the class's own
 * address.
 */
final readonly class ReadCoursePicture
{
    /**
     * @param  CoursePictures  $pictures  Gives the picture.
     * @param  PermissionAnswer  $permissions  Whether the caller reads every course.
     */
    public function __construct(
        private CoursePictures $pictures,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * The picture.
     *
     * @param  Request  $request  The request.
     * @param  CourseRecord|CourseForAudience  $courseId  The course the path names, which the picture's path is resolved under.
     * @param  CoursePictureInPath  $coursePictureId  Its picture the path names.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` where the picture's file is gone, or for a
     *                                    retired course to a caller who does not read every course;
     *                                    `unavailable` when it cannot be given now.
     */
    public function __invoke(Request $request, CourseRecord|CourseForAudience $courseId, CoursePictureInPath $coursePictureId): StoredFileDownload|Refusal
    {
        $caller = Caller::of($request);
        if (! $courseId instanceof CourseForAudience && $this->permissions->holdsForEveryRecord($caller, Permission::EventsCourseView) !== true && $this->permissions->holdsForEveryRecord($caller, Permission::EventsCourseEdit) !== true) {
            AnswerWithheld::mark($request);

            return StandardRefusals::notFound();
        }

        return $this->pictures->download($coursePictureId->picture);
    }
}
