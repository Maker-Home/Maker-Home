<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Courses;

use App\ApiClient\AddCourseInstructorRequest;
use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/courses/{courseId}/instructors/{personId}`: add a person to a course's instructors
 * (docs/design.md CERT-11, addCourseInstructor), from Add on the page that finds them. The API grants them
 * the course's certification for its teachers, and asks for a recent reauthentication, so the first
 * answer may draw the dialog that confirms it is you, and its one answer sends the act again. A refusal is
 * shown in the server's words, back on the page that finds them with the words that were searched for,
 * which the form carries. Done, back to the course's page.
 */
final readonly class AddCourseInstructor
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The course's page.
     * @param  AdminAnswers  $answers  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private AdminAnswers $answers,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, which carries the words that were searched for.
     * @param  string  $courseId  The course's id, from the path.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $courseId, string $personId): RedirectResponse
    {
        $find = FormInput::filled($request, FindCourseInstructor::FIND);
        $backTo = $this->urls->route('admin.courses.instructors.find', ['courseId' => $courseId, ...($find === null ? [] : [FindCourseInstructor::FIND => $find])]);
        $added = $this->api->addCourseInstructor($courseId, new AddCourseInstructorRequest($personId));
        if ($added instanceof Refusal) {
            return $this->answers->actionRefused($added, 'addCourseInstructor', ['courseId' => $courseId, 'personId' => $personId], $request, $backTo);
        }

        return $this->answers->done($this->urls->route('admin.courses.show', ['courseId' => $courseId]), $added->person->name.' is an instructor of this course.');
    }
}
