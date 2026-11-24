<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ClassDemand;

use App\ApiClient\Course;
use App\ApiClient\CourseDemand;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/classDemand`: the Demand tab of Class demand (docs/design.md EVT-20, REP-10, ADM-1,
 * listCourses), each course with its demand in numbers and its status, paged by the API's cursor; the
 * expiring holders are drawn as {@see ExpiringDemand} says. A row's number of people interested leads to
 * them, and its number of offers to the offers, where the person may list each ({@see ClassDemandLinks});
 * its Schedule a class opens the event form with the course chosen, drawn disabled for a person who may
 * not manage events. A person who may not read the demand but may
 * open another tab is led to the first of those; one who may open none is refused as the API refuses a
 * missing permission. Both are settled before the address is read. The tab is drawn from what its list
 * declares ({@see ClassDemandList}): its address is read by the list's reader, and the API is asked with
 * that. Over the courses stands the list's bar ({@see ListBars}): one form with Needs a teacher and Not
 * meeting demand, sent by its one Apply, then Clear all. An address the reader had to mend is answered with
 * a redirect to the address as mended before anything is read. A refusal is shown above the rows in the
 * API's words, on a page answered with the status that refusal has on every screen
 * ({@see AdminAnswers::statusOf()}).
 */
final readonly class ShowDemand
{
    /**
     * @param  ClassDemandList  $courses  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  AdminAnswers  $pages  The page for a person who may open no tab.
     * @param  RefusalsForPeople  $refusals  A refused list, as the page shows it.
     * @param  ClassDemandTabs  $tabs  The tabs the person may not open.
     * @param  ClassDemandLinks  $links  Where a course's or a class's name, and a row's numbers, lead.
     * @param  CurrentPerson  $access  Whether the person may schedule a class.
     * @param  ExpiringDemand  $expiring  Whether the expiring holders are drawn.
     * @param  UrlGenerator  $urls  The tab the person is led to.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ClassDemandList $courses,
        private ListRegistry $lists,
        private ListBars $bars,
        private AdminAnswers $pages,
        private RefusalsForPeople $refusals,
        private ClassDemandTabs $tabs,
        private ClassDemandLinks $links,
        private CurrentPerson $access,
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
        $unopened = $this->pages->unlessRoleGives(PermissionKey::EventsDemandView, PermissionKey::EventsDemandMineView, ClassDemandTabs::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $list = $this->lists->named(ClassDemandList::ROUTE);
        $query = $this->bars->shownOnly($list, ListReader::read($list, $request->query->all()));
        $asked = FormInput::query($request, ListDeclaration::VIEW);
        $view = $asked !== null && $this->bars->namesView($list, $asked) ? $asked : null;
        $mended = $this->bars->mended($list, $request->query->all(), $query, $view);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        $bar = $this->bars->bar($list, $query, $view);
        if ($bar->openView !== $view) {
            return new RedirectResponse($this->bars->address($list, $query, null), 303);
        }
        $courses = $this->courses->page($query);
        $refusal = $courses instanceof Refusal ? $this->refusals->forPerson($courses, 'listCourses') : null;
        $items = $courses instanceof Refusal ? [] : $courses->items;
        $filters = $query->withoutPage();
        $courseIds = array_map(static fn (Course $course): string => $course->id, $items);

        return new Response($this->views->make('admin.classDemand.demand', [
            'courses' => $courses instanceof Refusal ? null : $courses,
            'refusal' => $refusal,
            'bar' => $bar,
            'filtered' => $filters !== [],
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'kept' => $filters,
            'disabledTabs' => $this->tabs->disabled(),
            'courseLinks' => $this->links->courses($courseIds),
            'interestedLinks' => $this->links->interested($courseIds),
            'offerLinks' => $this->links->offers($courseIds),
            'maySchedule' => $this->access->holds(PermissionKey::EventsEventManage),
            'classLinks' => $this->links->classes(array_map(static fn (Course $course): ?string => $course->nextClass?->id, $items)),
            'expiring' => $this->expiring->shown(array_map(static fn (Course $course): ?CourseDemand => $course->demand, $items)),
        ])->render(), $refusal === null ? 200 : AdminAnswers::statusOf($refusal));
    }
}
