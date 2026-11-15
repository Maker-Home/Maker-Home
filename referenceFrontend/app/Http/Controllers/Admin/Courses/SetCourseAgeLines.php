<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Courses;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/courses/{courseId}/ageLines`: a course's lines for the age bands, saved together
 * (docs/design.md AGE-4, PRM-13, changeCourse with its lines alone). Every band the page drew is sent with
 * its line, at the place the page drew it, so a line the API refuses, for an age that starts no band since
 * the page was drawn, comes back marked on its own question. Each change of a line is in the audit trail.
 */
final readonly class SetCourseAgeLines
{
    /** The form's name on the course's page. */
    public const string FORM = 'ageLines';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The course's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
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
        $lines = (new CourseInput($request))->toAgeLines();
        $changed = $lines instanceof Refusal ? $lines : $this->api->changeCourse($courseId, $lines);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeCourse', self::FORM, $page);
        }

        return $this->outcome->done($request, $page, 'Who may come was saved.');
    }
}
