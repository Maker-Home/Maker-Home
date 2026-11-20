<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Courses;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\FileUploads;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/courses`: make a course (docs/design.md EVT-1, EVT-5, createCourse), with its name, its
 * description and the defaults it gives its classes. A default left empty is left out, so the course
 * gives none, and never sent as zero ({@see CourseInput}). A price in another currency than the
 * organization's is refused by the API, on its field. The form carries the idempotency key its page drew,
 * so a second press makes no second course (API-4, R64).
 *
 * A picture chosen on the form ({@see CoursePictureInput}) is set once the course is made. A file that did
 * not arrive is refused before anything is sent; a refusal of the course sends no picture and asks for
 * it again beside the field. Where the picture is refused once the course is made, the course's page
 * says in a notice that stays that its picture was not saved, in the server's words.
 */
final readonly class CreateCourse
{
    /** The form's name on its page. */
    public const string FORM = 'course';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The course's page and the form's.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  AdminFeedback  $feedback  What the course's page says of a picture refused.
     * @param  RefusalsForPeople  $refusals  A refusal of the picture as a person reads it.
     * @param  FileUploads  $uploads  The one reader of the picture chosen.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
        private RefusalsForPeople $refusals,
        private FileUploads $uploads,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $backTo = $this->urls->route('admin.courses.create');
        $picture = CoursePictureInput::of($request, false, $this->uploads);
        $early = $picture->refusedBeforeSending();
        if ($early !== null) {
            return $this->outcome->refused($request, $early, 'createCourse', self::FORM, $backTo);
        }
        $course = (new CourseInput($request))->toCreate();
        $made = $course instanceof Refusal ? $course : $this->api->createCourse($course, FormInput::text($request, IdempotencyKeys::FIELD));
        if ($made instanceof Refusal) {
            $back = $this->outcome->refused($request, $made, 'createCourse', self::FORM, $backTo);
            $picture->chooseAgain($this->feedback, self::FORM);

            return $back;
        }
        $page = $this->urls->route('admin.courses.show', ['courseId' => $made->id]);
        $sent = $picture->send($this->api, $this->refusals, $made->id);
        if ($sent instanceof ShownRefusal) {
            $this->feedback->keep(CoursePictureInput::NOT_SAVED, ['words' => CoursePictureInput::notSavedWords($sent->message)]);

            return new RedirectResponse($page, 303);
        }

        return $this->outcome->done($request, $page, 'The course was created.');
    }
}
