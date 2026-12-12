<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Courses;

use App\Http\Requests\Courses\SetCoursePictureRequest;
use App\Http\Resources\Courses\Course;
use App\Models\Courses\Course as CourseRecord;
use App\Services\Courses\CoursePictures;
use App\Services\Courses\CourseResources;
use App\Support\Api\Caller;
use App\Support\Courses\CourseForAudience;
use App\Support\Files\FileRefused;
use App\Support\Refusal;

/**
 * Set a course's picture, in place of the one it had (docs/design.md EVT-1, EVT-38, SEC-17): a course has
 * one, and every class of it shows it as its own. Its type is read from its bytes, whatever it is said to
 * be, and its width and height from its own header. It has a new id each time, and the earlier picture is
 * removed in the same change. A retired course's is still set. Each class of it still shown is announced
 * as changed, so each place it is posted shows the new picture. The answer is the course as its read gives
 * it to the caller, which names the new picture, with its new tag.
 */
final readonly class SetCoursePicture
{
    /**
     * @param  CoursePictures  $pictures  Keeps the picture.
     * @param  CourseResources  $resources  The course as its read gives it to the caller.
     */
    public function __construct(
        private CoursePictures $pictures,
        private CourseResources $resources,
    ) {}

    /**
     * Set it.
     *
     * @param  SetCoursePictureRequest  $request  The picture.
     * @param  CourseRecord|CourseForAudience  $courseId  The course the path names.
     * @return Course|Refusal A refusal with code `fileRefused` for a picture of a type not taken, too
     *                        large, too wide or tall, or empty; `requestTooLarge` for a body past
     *                        what one request may carry; `unavailable` when no file can be kept
     *                        now, or when fewer bytes arrived than the call stated.
     */
    public function __invoke(SetCoursePictureRequest $request, CourseRecord|CourseForAudience $courseId): Course|Refusal
    {
        $sent = $request->sentFile($this->pictures->largestBytes());
        if ($sent instanceof Refusal) {
            return $sent;
        }
        $course = CourseForAudience::courseOf($courseId);
        $kept = $this->pictures->set($course, $sent);
        if ($kept instanceof FileRefused) {
            return $kept->refusal();
        }

        return $kept instanceof Refusal ? $kept : $this->resources->course($course->refresh(), Caller::of($request));
    }
}
