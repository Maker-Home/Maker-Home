<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ClassDemand;

use App\ApiClient\ApiClient;
use App\ApiClient\Course;
use App\ApiClient\CourseDemand;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/classDemand`: the Demand tab of Class demand (docs/design.md EVT-20, REP-10, listCourses),
 * each course with its demand in numbers and its status, paged by the API's cursor and filtered on
 * Needs a teacher and Not meeting demand; the expiring holders are drawn as {@see ExpiringDemand} says. A person who may not read the demand but may open another tab
 * is led to the first of those; one who may open none is refused as the API refuses a missing permission.
 */
final readonly class ShowDemand
{
    /** The filters, by the query's field, and what each says. */
    public const array FILTERS = ['needsTeacher' => ClassDemandWords::NEEDS_TEACHER, 'notMeetingDemand' => ClassDemandWords::NOT_MEETING_DEMAND];

    /** Each filter's values in the query, and what each asks the API. */
    public const array VALUES = ['yes' => true, 'no' => false];

    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  ClassDemandTabs  $tabs  The tabs the person may not open.
     * @param  ClassDemandLinks  $links  Where a course's or a class's name leads.
     * @param  ExpiringDemand  $expiring  Whether the expiring holders are drawn.
     * @param  UrlGenerator  $urls  The tab the person is led to.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
        private ClassDemandTabs $tabs,
        private ClassDemandLinks $links,
        private ExpiringDemand $expiring,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filters and the cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $first = $this->tabs->firstOpen();
        if ($first !== null && $first !== 'admin.classDemand.index') {
            return new RedirectResponse($this->urls->route($first));
        }
        $unopened = $this->pages->unlessRoleGives(PermissionKey::EventsDemandView, ClassDemandTabs::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $filters = [];
        foreach (array_keys(self::FILTERS) as $name) {
            $value = FormInput::query($request, $name);
            if ($value !== null && array_key_exists($value, self::VALUES)) {
                $filters[$name] = $value;
            }
        }
        $cursor = FormInput::query($request, 'cursor');
        $courses = $this->api->listCourses(
            needsTeacher: isset($filters['needsTeacher']) ? self::VALUES[$filters['needsTeacher']] : null,
            notMeetingDemand: isset($filters['notMeetingDemand']) ? self::VALUES[$filters['notMeetingDemand']] : null,
            cursor: $cursor,
        );
        if ($courses instanceof Refusal) {
            return $this->pages->refusedPage($courses, 'listCourses', ClassDemandTabs::TITLE);
        }

        return new Response($this->views->make('admin.classDemand.demand', [
            'courses' => $courses,
            'filters' => $filters,
            'disabledTabs' => $this->tabs->disabled(),
            'courseLinks' => $this->links->courses(array_map(static fn (Course $course): string => $course->id, $courses->items)),
            'classLinks' => $this->links->classes(array_map(static fn (Course $course): ?string => $course->nextClass?->id, $courses->items)),
            'expiring' => $this->expiring->shown(array_map(static fn (Course $course): ?CourseDemand => $course->demand, $courses->items)),
        ])->render());
    }
}
