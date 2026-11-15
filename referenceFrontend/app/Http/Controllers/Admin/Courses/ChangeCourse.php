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
 * `PATCH /admin/courses/{courseId}`: change a course's name, description and defaults (docs/design.md
 * EVT-1, EVT-5, changeCourse). Only the fields typed otherwise than the page was drawn with are sent, a
 * default emptied is sent as null, which takes it away, and a form with nothing changed calls nothing
 * ({@see CourseInput::toChange()}). No class already made from the course changes: each kept what it took
 * when it was made, as the API says.
 */
final readonly class ChangeCourse
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The course's page and the form's.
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
        $change = (new CourseInput($request))->toChange();
        if ($change === null) {
            return $this->outcome->done($request, $page, 'Nothing was changed.');
        }
        $changed = $change instanceof Refusal ? $change : $this->api->changeCourse($courseId, $change);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeCourse', CreateCourse::FORM, $this->urls->route('admin.courses.edit', ['courseId' => $courseId]));
        }

        return $this->outcome->done($request, $page, 'The course was changed.');
    }
}
