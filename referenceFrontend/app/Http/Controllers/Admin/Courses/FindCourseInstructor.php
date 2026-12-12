<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Courses;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Services\Admin\AdminResponses;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\RespondsWith;
use App\Support\Kit\Combobox;
use App\Support\Search\TypedWords;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/courses/{courseId}/instructors/new`, and the same by POST: Add an instructor, from a course's page (docs/design.md
 * CERT-11): the course (readCourse), and a search of the roll by the words of a name or an email address
 * (listPeople), ten at a time by its own cursor, only once enough is typed. Each person found has Add,
 * a form that adds them to the course's instructors ({@see AddCourseInstructor}). Its box is the kit's
 * combobox, which asks this page by POST as a person types and reads its rows; with script off it is a GET
 * form, and each search is a page of its own.
 * It opens only for a person whose role reads every course ({@see AdminResponses::unlessRoleGrants()}).
 */
#[RespondsWith(PageReason::ScriptCall)]
final readonly class FindCourseInstructor
{
    /** The page's title. */
    public const string TITLE = 'Add an instructor';

    /** The query's name of the search's cursor. */
    public const string CURSOR = 'cursor';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $pages  The page for a refusal of the course.
     * @param  RefusalsForPeople  $refusals  A refused search as the page shows it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private AdminResponses $pages,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the words and the cursor in its query, or the words in its body for a POST.
     * @param  string  $courseId  The course's id, from the path.
     */
    public function __invoke(Request $request, string $courseId): Response
    {
        $unopened = $this->pages->unlessRoleGrants('readCourseNeighbors', self::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $course = $this->pool->readCourse($courseId)->answer();
        if ($course instanceof Refusal) {
            return $this->pages->refusedPage($course, 'readCourse', self::TITLE);
        }
        $words = TypedWords::sent($request);
        $found = $words->askable() ? $this->pool->listPeople($words->text, cursor: FormInput::query($request, self::CURSOR), limit: Combobox::ROWS, returnTotalSize: true)->answer() : null;
        $refusal = $found instanceof Refusal ? $this->refusals->forPerson($found, 'listPeople') : null;

        return new Response($this->views->make('admin.courses.findInstructor', [
            'course' => $course,
            'words' => $words->text,
            'found' => $found instanceof Refusal ? null : $found,
            'refusal' => $refusal,
        ])->render(), $refusal === null ? 200 : AdminResponses::statusOf($refusal));
    }
}
