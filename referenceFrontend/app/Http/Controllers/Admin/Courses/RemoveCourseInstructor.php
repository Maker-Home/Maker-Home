<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Courses;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/courses/{courseId}/instructors/{personId}`: take a person off a course's instructors
 * (docs/design.md CERT-11, removeCourseInstructor), from the "are you sure" of Remove on their row of the
 * Instructors card. The API revokes their certification for the course's teachers; they stay on the classes
 * they are named on. A refusal is shown in the server's words, inside the card. Back to the course's page.
 */
final readonly class RemoveCourseInstructor
{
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
     * @param  Request  $request  The box's form, which carries nothing but its path.
     * @param  string  $courseId  The course's id, from the path.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $courseId, string $personId): RedirectResponse
    {
        $removed = $this->api->removeCourseInstructor($courseId, $personId);
        if ($removed instanceof Refusal) {
            return $this->outcome->refused($request, $removed, 'removeCourseInstructor', CourseInstructorCard::FORM, CourseInstructorCard::backTo($request, $this->urls->route('admin.courses.show', ['courseId' => $courseId])), ['courseId' => $courseId, 'personId' => $personId]);
        }

        return $this->responses->shown($this->urls->route('admin.courses.show', ['courseId' => $courseId]), ShowCourse::INSTRUCTORS);
    }
}
