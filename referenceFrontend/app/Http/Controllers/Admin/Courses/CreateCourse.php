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
 *
 * Before the picture, the tax class of the seat and of the materials fee of every class of it chosen on the
 * form apart from the class of its type is set ({@see CourseTaxClasses::toSetOnNew()}), the seat first,
 * the first with the version tag the creation answered and each after with the tag the line before answered, where the form drew the fields and sent them.
 * A class chosen by a person known not to be allowed to set it, which the form draws disabled, is answered before
 * anything is sent, as its disabled select would be ({@see FormOutcome::notPermitted()}).
 * Where a class is refused, a reauthentication asked among them, the course stands: the picture is still
 * sent, and the browser goes on to the course's page, which says in a notice that stays that its tax classes
 * were not saved, in the server's words, beside the picture's own notice where it too was refused. The
 * picture goes with the course's version tag the creation answered, or, where a line's class was set, the tag
 * the last line's write answered.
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
     * @param  CourseTaxClasses  $taxClasses  The tax class of the lines of every class of the new course.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
        private RefusalsForPeople $refusals,
        private FileUploads $uploads,
        private CourseTaxClasses $taxClasses,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $backTo = $this->urls->route('admin.courses.create');
        // A press of Add or Remove of a pricing level with script off draws the form again, saving nothing.
        $rows = $this->outcome->rowsChanged($request, self::FORM, $backTo);
        if ($rows !== null) {
            return $rows;
        }
        $picture = CoursePictureInput::of($request, false, $this->uploads);
        if ($this->taxClasses->chosenOnNewWithoutPermission($request)) {
            return $this->outcome->notPermitted($request, self::FORM, $backTo);
        }
        $early = $picture->refusedBeforeSending();
        if ($early !== null) {
            return $this->outcome->refused($request, $early, 'createCourse', self::FORM, $backTo);
        }
        $course = (new CourseInput($request))->toCreate();
        if ($course instanceof Refusal) {
            return $this->refused($request, $course, $picture, $backTo);
        }
        $made = $this->api->createCourse($course, FormInput::text($request, IdempotencyKeys::FIELD));
        if ($made instanceof Refusal) {
            return $this->refused($request, $made, $picture, $backTo);
        }
        $page = $this->urls->route('admin.courses.show', ['courseId' => $made->id]);
        $etag = $made->etag;
        $notSaved = false;
        foreach ($this->taxClasses->toSetOnNew($made->id, $request) as $chosen) {
            $classed = $this->api->setCourseTaxClass($made->id, $chosen['line'], $chosen['body'], $etag);
            if ($classed instanceof Refusal) {
                $this->feedback->keep(CourseTaxClasses::NOT_SAVED, ['words' => $this->taxClasses->refusedOnNew($classed)]);
                $notSaved = true;

                break;
            }
            $etag = $classed->etag;
        }
        $sent = $picture->sendPicture($made->id, $etag, $this->api, $this->refusals);
        if ($sent instanceof ShownRefusal) {
            $this->feedback->keep(CoursePictureInput::NOT_SAVED, ['words' => CoursePictureInput::notSavedWords($sent->message)]);
        }
        if ($notSaved || $sent instanceof ShownRefusal) {
            return new RedirectResponse($page, 303);
        }

        return $this->outcome->done($request, $page, 'The course was created.');
    }

    /**
     * Back to the form with the refusal of the course, and the picture asked for again.
     *
     * @param  Request  $request  The form's request.
     * @param  Refusal  $refusal  The refusal, the form's own or the API's.
     * @param  CoursePictureInput  $picture  The picture chosen.
     * @param  string  $backTo  The form's page.
     */
    private function refused(Request $request, Refusal $refusal, CoursePictureInput $picture, string $backTo): RedirectResponse
    {
        $back = $this->outcome->refused($request, $refusal, 'createCourse', self::FORM, $backTo);
        $picture->chooseAgain($this->feedback, self::FORM);

        return $back;
    }
}
