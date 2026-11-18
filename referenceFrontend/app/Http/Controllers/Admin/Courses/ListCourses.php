<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Courses;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/courses`: the courses not retired, by name (docs/design.md EVT-1, ADM-1, listCourses),
 * paged by the API's cursor, each with the defaults it gives its classes, and the way to make one for a
 * person who may manage courses.
 * It opens only for a person whose role reads every course ({@see AdminAnswers::unlessRoleGives()}).
 */
final readonly class ListCourses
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
     * @param  Request  $request  The request, with the cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $unopened = $this->pages->unlessRoleGives(PermissionKey::EventsCourseView, 'Courses');
        if ($unopened !== null) {
            return $unopened;
        }
        $cursor = FormInput::query($request, 'cursor');
        $courses = $this->api->listCourses(cursor: $cursor);
        if ($courses instanceof Refusal) {
            return $this->pages->refusedPage($courses, 'listCourses', 'Courses');
        }

        return new Response($this->views->make('admin.courses.index', [
            'courses' => $courses,
            'cursor' => $cursor,
            'mayManage' => $this->access->holds(PermissionKey::EventsCourseManage),
        ])->render());
    }
}
