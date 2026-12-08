<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ClassReviews;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Models\ClassReviews\ClassReviewPicture;
use App\Models\Courses\Course as CourseRecord;
use App\Services\ClassReviews\ClassReviewPictures;
use App\Support\Api\AnswerWithheld;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Courses\CourseForAudience;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read an approved picture of a review of a class of a course, as the file (docs/design.md EVT-47, POR-8, SEC-10,
 * SEC-17): the gallery of the course's page, for anyone, a visitor too, while the course is not retired; a
 * retired course's for whoever reads every course alone. A picture not approved, one of another course's
 * classes, and one removed are answered not found, as an id that names none. Its bytes never change under its id.
 */
final readonly class ReadCourseClassReviewPicture
{
    /**
     * @param  ClassReviewPictures  $pictures  Gives the picture.
     * @param  PermissionAnswer  $permissions  Whether the caller reads every course.
     */
    public function __construct(
        private ClassReviewPictures $pictures,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * The picture.
     *
     * @param  Request  $request  The request.
     * @param  CourseRecord|CourseForAudience  $courseId  The course the path names, which the picture's path is resolved under.
     * @param  ClassReviewPicture  $classReviewPictureId  An approved picture of its classes' reviews the path names.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` where the picture's file is gone, or for a
     *                                    retired course to a caller who does not read every course;
     *                                    `unavailable` when it cannot be given now.
     */
    public function __invoke(Request $request, CourseRecord|CourseForAudience $courseId, ClassReviewPicture $classReviewPictureId): StoredFileDownload|Refusal
    {
        $caller = Caller::of($request);
        if (! $courseId instanceof CourseForAudience && $this->permissions->holdsForEveryRecord($caller, Permission::EventsCourseView) !== true && $this->permissions->holdsForEveryRecord($caller, Permission::EventsCourseEdit) !== true) {
            AnswerWithheld::mark($request);

            return StandardRefusals::notFound();
        }

        return $this->pictures->download($classReviewPictureId);
    }
}
