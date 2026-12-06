<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Classes;

use App\Http\Controllers\Public\Events\ShowEventPicture;
use App\Services\Links\LinkApi;
use App\Support\Events\EventPictureFile;
use Illuminate\Http\Response;

/**
 * `GET /courses/{courseId}/pictures/{coursePictureId}`: a course's picture as anyone may see it
 * (docs/design.md POR-8, EVT-38, `readCoursePicture`), which the visitor's Classes page and a course's page
 * draw. It serves nobody in particular, as an event's picture for anyone does
 * ({@see ShowEventPicture}): its route stands outside the web group's
 * steps (routes/web/coursePictures.php), so it starts and reads no session and no sign-in, and its one call
 * carries the frontend's key and no person's token. The server gives the picture of every course not
 * retired so; a retired course's, an old id and an id that names nothing are all not found alike. What it
 * answers is {@see EventPictureFile}'s.
 */
final readonly class ShowCoursePicture
{
    /**
     * The path of a course's picture on the frontend, as its route serves it: the course's page, then
     * `/pictures/` and the picture's id.
     *
     * @param  string  $courseId  The course.
     * @param  string  $coursePictureId  Its picture.
     */
    public static function path(string $courseId, string $coursePictureId): string
    {
        return '/courses/'.rawurlencode($courseId).'/pictures/'.rawurlencode($coursePictureId);
    }

    /**
     * @param  LinkApi  $api  The API, called with no person's token.
     */
    public function __construct(private LinkApi $api) {}

    /**
     * The picture.
     *
     * @param  string  $courseId  The course.
     * @param  string  $coursePictureId  Its picture.
     */
    public function __invoke(string $courseId, string $coursePictureId): Response
    {
        return EventPictureFile::answer($this->api->client(null)->readCoursePicture($courseId, $coursePictureId));
    }
}
