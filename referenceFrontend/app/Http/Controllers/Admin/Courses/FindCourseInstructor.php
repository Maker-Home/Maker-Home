<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Courses;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/courses/{courseId}/instructors/new`: Add an instructor, from a course's page (docs/design.md
 * CERT-11): the course (readCourse), and a search of the roll by the words of a name or an email address
 * (listPeople), ten at a time by its own cursor, only once something is typed. Each person found has Add,
 * a form that adds them to the course's instructors ({@see AddCourseInstructor}). Each search is a page of
 * its own: its box is a GET form, which works with script off.
 * It opens only for a person whose role reads every course ({@see AdminAnswers::unlessRoleGives()}).
 */
final readonly class FindCourseInstructor
{
    /** The page's title. */
    public const string TITLE = 'Add an instructor';

    /** The query's name of the words searched for. */
    public const string FIND = 'find';

    /** The query's name of the search's cursor. */
    public const string CURSOR = 'cursor';

    /** How many people a page of the search shows. */
    private const int FEW = 10;

    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The page for a refusal of the course.
     * @param  RefusalsForPeople  $refusals  A refused search as the page shows it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the words and the cursor in its query.
     * @param  string  $courseId  The course's id, from the path.
     */
    public function __invoke(Request $request, string $courseId): Response
    {
        $unopened = $this->pages->unlessRoleGives(PermissionKey::EventsCourseView, PermissionKey::EventsCourseMineView, self::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $course = $this->api->readCourse($courseId);
        if ($course instanceof Refusal) {
            return $this->pages->refusedPage($course, 'readCourse', self::TITLE);
        }
        $find = FormInput::query($request, self::FIND);
        $found = $find === null ? null : $this->api->listPeople($find, cursor: FormInput::query($request, self::CURSOR), limit: self::FEW);
        $refusal = $found instanceof Refusal ? $this->refusals->forPerson($found, 'listPeople') : null;

        return new Response($this->views->make('admin.courses.findInstructor', [
            'course' => $course,
            'find' => $find,
            'found' => $found instanceof Refusal ? null : $found,
            'refusal' => $refusal,
        ])->render(), $refusal === null ? 200 : AdminAnswers::statusOf($refusal));
    }
}
