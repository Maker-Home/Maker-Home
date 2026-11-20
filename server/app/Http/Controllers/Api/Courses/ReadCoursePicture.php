<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Courses;

use App\Models\Courses\Course as CourseRecord;
use App\Services\Courses\CoursePictures;
use App\Support\Courses\CourseForAudience;
use App\Support\Courses\CoursePictureInPath;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;

/**
 * Read a course's picture, as the file (docs/design.md EVT-1, EVT-38, SEC-17): for every caller who may
 * read the course, its audience and whoever reads every course, a retired course's for those alone. A
 * picture since replaced or removed is not found, as one that never was. Its bytes never change under its
 * id. A class's page reads the same picture at the class's own address.
 */
final readonly class ReadCoursePicture
{
    /**
     * @param  CoursePictures  $pictures  Gives the picture.
     */
    public function __construct(private CoursePictures $pictures) {}

    /**
     * The picture.
     *
     * @param  CourseRecord|CourseForAudience  $courseId  The course the path names, which the picture's path is resolved under.
     * @param  CoursePictureInPath  $coursePictureId  Its picture the path names.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` where the picture's file is gone;
     *                                    `unavailable` when it cannot be given now.
     */
    public function __invoke(CourseRecord|CourseForAudience $courseId, CoursePictureInPath $coursePictureId): StoredFileDownload|Refusal
    {
        return $this->pictures->download($coursePictureId->picture);
    }
}
