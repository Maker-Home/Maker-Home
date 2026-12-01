<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Events\EventPictureInput;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Portal\PortalAnswers;
use App\Support\Admin\FormFaults;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/teaching/courses/{courseId}/text`: Edit the course, on the member's side, the page where a
 * person on a course's list of instructors changes its description and its picture, which every class of
 * it shows as its own (`changeCourseText`, `setCoursePicture`, `removeCoursePicture`). It is a page of its
 * own that opens in the modal, from a class's card or from Courses you teach on Classes: the description,
 * with the words that what to bring and wear and the materials go there, the kit's picture field, Remove
 * the picture, and Save ({@see ChangeCourseText}). The query's `eventId` names the class whose card opened
 * it, so the save lands back there; without it the save lands on Classes. Where the course answers that
 * the person is not on its list of instructors (`yours.instructor` null), the fields are drawn disabled
 * with the sentence that only its instructors can edit it. A refusal comes back in the server's words,
 * with what was typed kept, a refusal of the picture beside its field.
 */
final readonly class ShowCourseText
{
    /** The page's title. */
    public const string TITLE = 'Edit the course';

    /** What is said where the person is not on the course's list of instructors. */
    public const string ONLY_INSTRUCTORS = 'Only the course\'s instructors can edit it.';

    /** The query's field that names the class whose card opened the page. */
    public const string FROM_EVENT = 'eventId';

    /** An id as the API gives one. */
    private const string ID = '/^[A-Za-z0-9]{22}$/';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalAnswers  $answers  The page when the course cannot be read.
     * @param  UrlGenerator  $urls  Where the form goes, and the way back.
     * @param  Session  $session  What the last sending of the form left.
     * @param  AdminFeedback  $feedback  Whether the description was saved before the picture was refused.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private PortalAnswers $answers,
        private UrlGenerator $urls,
        private Session $session,
        private AdminFeedback $feedback,
        private Factory $views,
    ) {}

    /**
     * The class whose card the page was opened from, where the request names one, as an id the API could
     * give; null otherwise.
     *
     * @param  ?string  $eventId  The id the request names, or null.
     */
    public static function fromEvent(?string $eventId): ?string
    {
        return $eventId !== null && preg_match(self::ID, $eventId) === 1 ? $eventId : null;
    }

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the class it was opened from in its query.
     * @param  string  $courseId  The course.
     */
    public function __invoke(Request $request, string $courseId): Response
    {
        $this->access->token();
        $course = $this->pool->readCourse($courseId)->answer();
        if ($course instanceof Refusal) {
            return $this->answers->refusedPage($course, 'readCourse', self::TITLE);
        }
        $eventId = self::fromEvent(is_string($request->query(self::FROM_EVENT)) ? $request->query(self::FROM_EVENT) : null);

        return new Response($this->views->make('portal.teaching.courseText', [
            'course' => $course,
            'allowed' => $course->yours?->instructor !== null,
            'faults' => FormFaults::fromSession($this->session),
            'form' => ChangeCourseText::FORM,
            'action' => $this->urls->route('portal.teaching.courses.text.change', ['courseId' => $course->id]),
            'back' => $eventId === null ? $this->urls->route('portal.classes') : $this->urls->route('portal.teaching.class', ['eventId' => $eventId]),
            'eventId' => $eventId,
            'othersSaved' => EventPictureInput::othersSaved($this->feedback),
            'pictureAddress' => $course->picture === null ? null : $this->urls->route('portal.teaching.courses.picture', ['courseId' => $course->id, 'coursePictureId' => $course->picture->id]),
        ])->render());
    }
}
