<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiClient;
use App\Support\Events\EventPictureFile;
use Illuminate\Http\Response;

/**
 * `GET /portal/teaching/courses/{courseId}/pictures/{coursePictureId}`: a course's picture as the member's
 * side page of its description and picture draws it ({@see ShowCourseText}, `readCoursePicture`), read by
 * the signed-in person's own session, so the server gives it to the people it says may read the course.
 * The route passes the sign-in door, so a browser with nobody signed in never reaches it. What it answers
 * is {@see EventPictureFile}'s; served to a signed-in person, it is kept by nothing
 * (App\Http\Middleware\MarkNoStore).
 */
final readonly class ShowCoursePicture
{
    /**
     * @param  ApiClient  $api  The API, as the signed-in person.
     */
    public function __construct(private ApiClient $api) {}

    /**
     * The picture.
     *
     * @param  string  $courseId  The course.
     * @param  string  $coursePictureId  Its picture.
     */
    public function __invoke(string $courseId, string $coursePictureId): Response
    {
        return EventPictureFile::answer($this->api->readCoursePicture($courseId, $coursePictureId));
    }
}
