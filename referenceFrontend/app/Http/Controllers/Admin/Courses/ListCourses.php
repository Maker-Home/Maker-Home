<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Courses;

use App\ApiClient\Course;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\ClassDemand\ClassDemandLinks;
use App\Services\Admin\AdminResponses;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/courses`: the courses not retired, by name or by when each was last offered (docs/design.md
 * EVT-1, ADM-1, listCourses), paged by the API's cursor, each with its last and next class, each a link to
 * the class's page where the person may open it, how many instructors it has where the API gives that,
 * and the defaults it gives its classes, and the way to make one for a person who may call `createCourse`. Over the list stands the list's bar ({@see ListBars}), drawn from what
 * the list declares ({@see CourseList}): its address is read by the list's reader, which keeps what the
 * operation allows, and an address it had to mend is answered with a redirect to the address as mended.
 * Its Views holds the saved views of the report `courseList`, and the open one is kept from the address
 * while the bar names it.
 * It opens only for a person whose role reads every course ({@see AdminResponses::unlessRoleGives()}).
 */
final readonly class ListCourses
{
    /**
     * @param  CourseList  $courses  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  Factory  $views  Blade.
     * @param  ClassDemandLinks  $links  The address of each class's page the person may open.
     */
    public function __construct(
        private CourseList $courses,
        private ListRegistry $lists,
        private ListBars $bars,
        private AdminResponses $pages,
        private Factory $views,
        private ClassDemandLinks $links,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the search, the filters and the cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $unopened = $this->pages->unlessRoleGives('readCourseNeighbors', 'Courses');
        if ($unopened !== null) {
            return $unopened;
        }
        $list = $this->lists->named(CourseList::ROUTE, CourseList::OPERATION);
        $query = $this->bars->shownOnly($list, ListReader::read($list, $request->query->all()));
        $asked = FormInput::query($request, ListDeclaration::VIEW);
        $view = $asked !== null && $this->bars->namesView($list, $asked) ? $asked : null;
        $mended = $this->bars->mended($list, $request->query->all(), $query, $view);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        // What the bar reads goes in the first round; the list itself once the address stands.
        $this->bars->ask($list, $query);
        $bar = $this->bars->bar($list, $query, $view);
        if ($bar->openView !== $view) {
            return new RedirectResponse($this->bars->address($list, $query, null), 303);
        }
        $courses = $this->courses->page($query);
        if ($courses instanceof Refusal) {
            return $this->pages->refusedPage($courses, 'listCourses', 'Courses');
        }

        return new Response($this->views->make('admin.courses.index', [
            'courses' => $courses,
            'classLinks' => $this->links->classes(array_merge(
                array_map(static fn (Course $course): ?string => $course->lastClass?->id, $courses->items),
                array_map(static fn (Course $course): ?string => $course->nextClass?->id, $courses->items),
            )),
            'countsInstructors' => array_filter($courses->items, static fn (Course $course): bool => $course->instructorCount !== null) !== [],
            'bar' => $bar,
            'filtered' => $query->withoutPage() !== [],
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'kept' => $query->withoutPage(),
        ])->render());
    }
}
