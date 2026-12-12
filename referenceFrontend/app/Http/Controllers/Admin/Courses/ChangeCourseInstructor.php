<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Courses;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeCourseInstructorRequest;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/courses/{courseId}/instructors/{personId}`: mark an instructor of a course active for it
 * or not (docs/design.md CERT-11, changeCourseInstructor), from Pause teaching or Resume teaching on their row
 * of the Instructors card. One press: it asks no reason and tells nobody. The form's `active` is `1` or `0`,
 * and anything else is refused with no call. A refusal is shown in the server's words, inside the card.
 * Back to the course's page. It goes with the version tag of the instructor's row as the list drew it ({@see
 * RecordTags}).
 */
final readonly class ChangeCourseInstructor
{
    /** The form's field that says active or not. */
    public const string ACTIVE = 'active';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The course's page.
     * @param  AdminResponses  $responses  Where the browser goes next.
     * @param  FormOutcome  $outcome  Back to the page with a refusal, named for the card.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private AdminResponses $responses,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The row's form, with `active`.
     * @param  string  $courseId  The course's id, from the path.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $courseId, string $personId): RedirectResponse
    {
        $active = match (FormInput::sent($request, self::ACTIVE)) {
            '1' => true,
            '0' => false,
            default => null,
        };
        $backTo = CourseInstructorCard::backTo($request, $this->urls->route('admin.courses.show', ['courseId' => $courseId]));
        if ($active === null) {
            return $this->responses->back(new ShownRefusal(RefusalCode::InvalidArgument->value, 'Choose whether the instructor is teaching or paused.', [self::ACTIVE => 'Choose one.']), $request, $backTo);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeCourseInstructor', CourseInstructorCard::FORM, $backTo);
        }
        $changed = $this->api->changeCourseInstructor($courseId, $personId, new ChangeCourseInstructorRequest($active), $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeCourseInstructor', CourseInstructorCard::FORM, $backTo, ['courseId' => $courseId, 'personId' => $personId]);
        }

        return $this->responses->shown($this->urls->route('admin.courses.show', ['courseId' => $courseId]), ShowCourse::INSTRUCTORS);
    }
}
