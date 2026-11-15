<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Courses;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/courses/{courseId}`: one course (docs/design.md EVT-1, EVT-5, AGE-4, readCourse), retired
 * or not, leading with what can be done to it for a person who may manage courses: Edit, in a modal, and
 * Retire, behind a box that asks first. Its defaults are shown as the API answers them, a default it does
 * not give told apart from zero. Its lines for the age bands are one question for each band readCourse
 * answers, saved together, or read only for a person who may not manage courses.
 */
final readonly class ShowCourse
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $courseId  The course's id, from the path.
     */
    public function __invoke(string $courseId): Response
    {
        $course = $this->api->readCourse($courseId);
        if ($course instanceof Refusal) {
            return $this->pages->refusedPage($course, 'readCourse', 'Course');
        }

        return new Response($this->views->make('admin.courses.show', [
            'course' => $course,
            'mayManage' => $this->access->holds(PermissionKey::EventsCourseManage),
        ])->render());
    }
}
