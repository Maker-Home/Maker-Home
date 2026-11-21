<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\OrganizationTime;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/courses/{courseId}/payArrangement`: the Instructor pay form of a course (docs/design.md
 * INS-3, setCoursePayArrangement), its own page, which the course's page opens in a modal. It is filled
 * from the arrangement readCourse answers, a flat fee for the class where nothing is set. It opens only for
 * a person whose role reads every course ({@see AdminAnswers::unlessRoleGives()}), as the course's page does.
 */
final readonly class ShowCoursePayArrangement
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  OrganizationTime  $organization  The organization's currency.
     * @param  Factory  $views  Blade.
     * @param  UrlGenerator  $urls  The form's address and the course's page.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
        private OrganizationTime $organization,
        private Factory $views,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  string  $courseId  The course's id, from the path.
     */
    public function __invoke(string $courseId): Response
    {
        $unopened = $this->pages->unlessRoleGives(PermissionKey::EventsCourseView, 'Instructor pay');
        if ($unopened !== null) {
            return $unopened;
        }
        $course = $this->api->readCourse($courseId);
        if ($course instanceof Refusal) {
            return $this->pages->refusedPage($course, 'readCourse', 'Instructor pay');
        }

        return new Response($this->views->make('admin.instructorPay.form', [
            'action' => $this->urls->route('admin.courses.payArrangement.set', ['courseId' => $course->id]),
            'back' => $this->urls->route('admin.courses.show', ['courseId' => $course->id]),
            'currency' => $this->organization->organization()->currency ?? 'USD',
            'drawn' => PayArrangementInput::drawn($course->payArrangement),
            'shares' => [],
            'etag' => $course->etag,
        ])->render());
    }
}
