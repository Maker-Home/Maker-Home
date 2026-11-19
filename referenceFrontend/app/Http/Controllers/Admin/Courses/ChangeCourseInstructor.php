<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Courses;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeCourseInstructorRequest;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/courses/{courseId}/instructors/{personId}`: mark an instructor of a course active for it
 * or not (docs/design.md CERT-11, changeCourseInstructor), from Mark active or Mark not active on their row
 * of the Instructors card. One press: it asks no reason and tells nobody. The form's `active` is `1` or `0`,
 * and anything else is refused with no call. A refusal is shown in the server's words, inside the card.
 * Back to the course's page.
 */
final readonly class ChangeCourseInstructor
{
    /** The form's field that says active or not. */
    public const string ACTIVE = 'active';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The course's page.
     * @param  AdminAnswers  $answers  Where the browser goes next.
     * @param  FormOutcome  $outcome  Back to the page with a refusal, named for the card.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private AdminAnswers $answers,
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
        if ($active === null) {
            return $this->answers->back(new ShownRefusal(RefusalCode::Malformed->value, 'Choose whether the instructor is active.', [self::ACTIVE => 'Choose one.']), $request);
        }
        $changed = $this->api->changeCourseInstructor($courseId, $personId, new ChangeCourseInstructorRequest($active));
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeCourseInstructor', CourseInstructorCard::FORM, CourseInstructorCard::backTo($request, $this->urls->route('admin.courses.show', ['courseId' => $courseId])), ['courseId' => $courseId, 'personId' => $personId]);
        }

        return $this->answers->done($this->urls->route('admin.courses.show', ['courseId' => $courseId]), $active ? 'Marked active.' : 'Marked not active.');
    }
}
