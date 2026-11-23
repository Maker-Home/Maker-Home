<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Courses;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Events\EventPictureInput;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\FileUploads;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/courses/{courseId}`: change a course's name, description and defaults (docs/design.md
 * EVT-1, EVT-5, changeCourse). Only the fields typed otherwise than the page was drawn with are sent, a
 * default emptied is sent as null, which takes it away, and a form with nothing changed calls nothing
 * ({@see CourseInput::toChange()}). No class already made from the course changes: each kept what it took
 * when it was made, as the API says. The documents it carries go in the same call, whole, where their ticks
 * or their order changed (docs/design.md CNT-7, {@see CourseInput::toChange()}).
 *
 * Its picture ({@see CoursePictureInput}) is sent after the fields are saved: a file chosen is set, the
 * tick removes it, and a file that did not arrive, or a file with the tick, is refused before anything is
 * sent. A refusal of the fields sends no picture. A picture refused once the fields were saved draws the
 * form again from the course as it now stands, with the server's words beside the field and the line that
 * the other changes were saved.
 *
 * The tax class of the seat and of the materials fee of every class of it is set first, before its fields,
 * where the form drew them and the class chosen is not the one the form was drawn with
 * ({@see CourseTaxClasses}), with the version tag the form was drawn with ({@see RecordTags}): a class chosen
 * over a version changed since is refused, and so is nothing else saved. A refusal comes back to the form in
 * the server's words beside its field, with what was typed; where the server asks a recent
 * reauthentication, its dialog is drawn over the form, and its one answer sends the form again. Its fields go
 * with the tag the form was drawn with, or, where a line's class was set, the tag the last line's write
 * answered; the picture goes with the tag the fields' save answered, or the fields' own tag where none were
 * sent. Nothing is read again for a tag.
 */
final readonly class ChangeCourse
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The course's page and the form's.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  AdminFeedback  $feedback  The refusal of the picture, for the form's page.
     * @param  RefusalsForPeople  $refusals  A refusal of the picture as a person reads it.
     * @param  FileUploads  $uploads  The one reader of the picture chosen.
     * @param  CourseTaxClasses  $taxClasses  The tax class of the lines of every class of it.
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
     * @param  string  $courseId  The course's id, from the path.
     */
    public function __invoke(Request $request, string $courseId): RedirectResponse
    {
        $page = $this->urls->route('admin.courses.show', ['courseId' => $courseId]);
        $form = $this->urls->route('admin.courses.edit', ['courseId' => $courseId]);
        $picture = CoursePictureInput::of($request, true, $this->uploads);
        $early = $picture->refusedBeforeSending();
        if ($early !== null) {
            return $this->outcome->refused($request, $early, 'changeCourse', CreateCourse::FORM, $form);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeCourse', CreateCourse::FORM, $form);
        }
        $change = (new CourseInput($request))->toChange();
        if ($change instanceof Refusal) {
            $back = $this->outcome->refused($request, $change, 'changeCourse', CreateCourse::FORM, $form);
            $picture->chooseAgain($this->feedback, CreateCourse::FORM);

            return $back;
        }
        $set = false;
        foreach ($this->taxClasses->toSetOnChange($request) as $chosen) {
            $classed = $this->api->setCourseTaxClass($courseId, $chosen['line'], $chosen['body'], $etag);
            if ($classed instanceof Refusal) {
                $back = $this->taxClasses->refusedOnForm($request, $classed, $chosen['line'], $courseId, CreateCourse::FORM, $form);
                $picture->chooseAgain($this->feedback, CreateCourse::FORM);

                return $back;
            }
            $etag = $classed->etag;
            $set = true;
        }
        if ($change !== null) {
            $changed = $this->api->changeCourse($courseId, $change, $etag);
            if ($changed instanceof Refusal) {
                $back = $this->outcome->refused($request, $changed, 'changeCourse', CreateCourse::FORM, $form);
                $picture->chooseAgain($this->feedback, CreateCourse::FORM);

                return $back;
            }
            $etag = $changed->etag;
        }
        $sent = $picture->sendPicture($courseId, $etag, $this->api, $this->refusals);
        if ($sent instanceof ShownRefusal) {
            $this->feedback->refused($sent, CreateCourse::FORM);
            if ($change !== null || $set) {
                $this->feedback->keep(EventPictureInput::OTHERS_SAVED, ['saved' => '1']);
            }

            return new RedirectResponse($form, 303);
        }

        return $this->outcome->done($request, $page, $change !== null || $set ? 'The course was changed.' : ($sent ?? 'Nothing was changed.'));
    }
}
