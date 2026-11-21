<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeCourseTextRequest;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Courses\CoursePictureInput;
use App\Http\Controllers\Admin\Events\EventPictureInput;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\FileUploads;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /portal/teaching/courses/{courseId}/text`: Save, on Edit the course ({@see ShowCourseText}). The
 * description goes first, through `changeCourseText`, and only where it was typed otherwise than the page
 * was drawn with (its field `drawn`); then the picture ({@see CoursePictureInput}): a file chosen is set,
 * the tick removes it. A file that did not arrive, or a file with the tick, is refused before anything is
 * sent. A refusal of the description sends no picture and comes back to the page in the server's words,
 * with what was typed kept and the picture asked for again beside its field; a picture refused once the
 * description was saved draws the page again from the course as it now stands, with the server's words
 * beside the field. Saved, it lands where the page was opened from: the class's card, named by the form's
 * `eventId`, or Teaching. The description goes with the course's version tag the form was drawn with ({@see
 * RecordTags}), and the picture with the tag the description's save answered, or the form's where the
 * description was not sent.
 */
final readonly class ChangeCourseText
{
    /** The form's name on its page. */
    public const string FORM = 'courseText';

    /** The field that carries what the description was drawn with. */
    public const string DRAWN = 'drawn';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The page, and where a save lands.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  AdminFeedback  $feedback  The refusal of the picture, for the page.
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
     * Save it.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $courseId  The course, from the path.
     */
    public function __invoke(Request $request, string $courseId): RedirectResponse
    {
        $eventId = ShowCourseText::fromEvent(FormInput::filled($request, ShowCourseText::FROM_EVENT));
        $page = $this->urls->route('portal.teaching.courses.text', ['courseId' => $courseId, ...($eventId === null ? [] : [ShowCourseText::FROM_EVENT => $eventId])]);
        $landing = $eventId === null ? $this->urls->route('portal.teaching') : $this->urls->route('portal.teaching.class', ['eventId' => $eventId]);
        $picture = CoursePictureInput::of($request, true, $this->uploads);
        $early = $picture->refusedBeforeSending();
        if ($early !== null) {
            return $this->outcome->refused($request, $early, 'changeCourseText', self::FORM, $page);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeCourseText', self::FORM, $page);
        }
        $description = self::oneEnding(FormInput::text($request, 'description'));
        $drawn = FormInput::group($request, self::DRAWN)['description'] ?? null;
        $changed = ! is_string($drawn) || self::oneEnding($drawn) !== $description;
        if ($changed) {
            $saved = $this->api->changeCourseText($courseId, new ChangeCourseTextRequest($description), $etag);
            if ($saved instanceof Refusal) {
                $back = $this->outcome->refused($request, $saved, 'changeCourseText', self::FORM, $page);
                $picture->chooseAgain($this->feedback, self::FORM);

                return $back;
            }
            $etag = $saved->etag;
        }
        $sent = $picture->sendPicture($courseId, $etag, $this->api, $this->refusals);
        if ($sent instanceof ShownRefusal) {
            $this->feedback->refused($sent, self::FORM);
            if ($changed) {
                $this->feedback->keep(EventPictureInput::OTHERS_SAVED, ['saved' => '1']);
            }

            return new RedirectResponse($page, 303);
        }

        return $this->outcome->done($request, $landing, $changed ? 'The course was changed.' : ($sent ?? 'Nothing was changed.'));
    }

    /**
     * Text with each line ended the one way, as a browser may send either.
     *
     * @param  string  $text  The text as sent.
     */
    private static function oneEnding(string $text): string
    {
        return str_replace(["\r\n", "\r"], "\n", $text);
    }
}
