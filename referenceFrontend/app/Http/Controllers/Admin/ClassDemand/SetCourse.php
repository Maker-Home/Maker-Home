<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ClassDemand;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeClassRequestRequest;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/classDemand/suggestions/{classRequestId}/course`: Set course, from its form
 * ({@see ShowSetCourse}) (`changeClassRequest`, docs/design.md EVT-17), with the course chosen alone. The
 * Suggestions tab then says "Course set" once; a refusal goes back to the form in the server's words,
 * the choice kept. It goes with the version tag of the suggestion's row as the list drew it ({@see
 * RecordTags}).
 */
final readonly class SetCourse
{
    /** The form's name on its page. */
    public const string FORM = 'setCourse';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The tab and the form's page.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $classRequestId  The suggestion.
     */
    public function __invoke(Request $request, string $classRequestId): RedirectResponse
    {
        $form = $this->urls->route('admin.classDemand.suggestions.course', ['classRequestId' => $classRequestId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeClassRequest', self::FORM, $form);
        }
        $courseId = FormInput::text($request, 'courseId');
        $changed = $courseId === ''
            ? new Refusal(new RefusalError(RefusalCode::Malformed->value, 'Choose a course.', 'The frontend did not send the form: no course was chosen.', ['courseId' => 'Choose a course.'], null, null, null, null, null, null, null, null, null, null, null, null))
            : $this->api->changeClassRequest($classRequestId, new ChangeClassRequestRequest(courseId: $courseId), $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeClassRequest', self::FORM, $form);
        }

        return $this->outcome->done($request, ClassDemandTabs::asPressedOn($request, $this->urls->route(ShowClassRequests::SUGGESTIONS)), 'Course set');
    }
}
