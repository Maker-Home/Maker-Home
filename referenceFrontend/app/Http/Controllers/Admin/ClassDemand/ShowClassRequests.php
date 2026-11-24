<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ClassDemand;

use App\ApiClient\ApiClient;
use App\ApiClient\ClassRequest;
use App\ApiClient\ClassRequestStatus;
use App\ApiClient\Course;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/classDemand/requests` and `GET /admin/classDemand/suggestions` (docs/design.md EVT-17,
 * EVT-20, listClassRequests): the people interested in one course, and the Suggestions tab of Class
 * demand, each paged by the API's cursor. The people interested are no tab: they are opened from a
 * course's row of the Demand tab or from the course's page, with the course in the query (`courseId`),
 * and the strip keeps Demand marked; opened with no course, the address leads to the Demand tab. The
 * course is read for its name and its totals of the days and the times; where it cannot be read, the
 * page names no course and draws neither. A person's name leads to their page where the person may open
 * people ({@see ClassDemandLinks}). Schedule a class, over the rows of a course not retired, opens the event
 * form with the course chosen, drawn disabled for a person who may not manage events. Each row has Close,
 * which asks the reason; a suggestion also has Set course. Both are drawn disabled for a person who may
 * not manage the requests.
 */
final readonly class ShowClassRequests
{
    /** The Suggestions tab's route; the other is the people interested in a course. */
    public const string SUGGESTIONS = 'admin.classDemand.suggestions';

    /** The tab the strip marks over the people interested in a course. */
    public const string DEMAND = 'admin.classDemand.index';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  ClassDemandTabs  $tabs  The tabs the person may not open.
     * @param  ClassDemandLinks  $links  Where a person's name leads.
     * @param  UrlGenerator  $urls  The Demand tab, for an address that names no course.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private ClassDemandTabs $tabs,
        private ClassDemandLinks $links,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the course and the cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $suggestions = $request->routeIs(self::SUGGESTIONS);
        $courseId = $suggestions ? null : FormInput::query($request, 'courseId');
        if (! $suggestions && $courseId === null) {
            return new RedirectResponse($this->urls->route(self::DEMAND));
        }
        $unopened = $this->pages->unlessRoleGives(PermissionKey::EventsClassRequestView, PermissionKey::EventsClassRequestMineView, ClassDemandTabs::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $cursor = FormInput::query($request, 'cursor');
        $listed = $this->api->listClassRequests(courseId: $courseId, status: ClassRequestStatus::Open, suggestion: $suggestions, cursor: $cursor);
        if ($listed instanceof Refusal) {
            return $this->pages->refusedPage($listed, 'listClassRequests', ClassDemandTabs::TITLE);
        }
        $view = [
            'listed' => $listed,
            'disabledTabs' => $this->tabs->disabled(),
            'mayManage' => $this->access->holds(PermissionKey::EventsClassRequestManage),
        ];
        if ($suggestions) {
            return new Response($this->views->make('admin.classDemand.suggestions', $view)->render());
        }
        $course = $this->api->readCourse($courseId);

        return new Response($this->views->make('admin.classDemand.requests', [
            ...$view,
            'currentTab' => self::DEMAND,
            'course' => $course instanceof Course ? $course : null,
            'maySchedule' => $this->access->holds(PermissionKey::EventsEventManage),
            'personLinks' => $this->links->people(array_map(static fn (ClassRequest $asked): ?string => $asked->person?->id, $listed->items)),
        ])->render());
    }
}
