<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Portal\PortalAnswers;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\CourseToTeach;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/teaching/applications/new`: Interested in teaching a course, from the head of Teaching
 * (docs/design.md EVT-41, POR-12), a page of its own that opens in the modal. Course, a dropdown of the
 * courses not retired (`listCourses`, every page up to {@see self::MOST_PAGES}): those that need teachers
 * first, then every other, each by name ({@see CourseToTeach}); a `courseId` in the query is chosen at
 * the start. What you know about it, required, and Submit ({@see ApplyToTeach}). A refusal comes back at
 * the top and at its field, in the server's words, what was chosen and typed kept. The form carries its
 * key, so a second press applies once.
 */
final readonly class ShowApplyToTeach
{
    /** The page's title, the words of the button that opens it. */
    public const string TITLE = 'Interested in teaching a course';

    /** The most courses read in one page. */
    public const int PAGE = 100;

    /** The most pages of courses read. */
    public const int MOST_PAGES = 10;

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalAnswers  $answers  The page when the courses cannot be read.
     * @param  IdempotencyKeys  $keys  The key the form carries.
     * @param  UrlGenerator  $urls  Where the form goes, and the way back.
     * @param  Session  $session  What the last sending of the form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private PortalAnswers $answers,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the query and what the last sending of the form left.
     */
    public function __invoke(Request $request): Response
    {
        $this->access->token();
        $courses = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $this->pool->listCourses(cursor: $cursor, limit: self::PAGE)->answer();
            if ($page instanceof Refusal) {
                return $this->answers->refusedPage($page, 'listCourses', self::TITLE);
            }
            array_push($courses, ...$page->items);
            $cursor = $page->nextCursor;
            $pages++;
        } while ($cursor !== null && $pages < self::MOST_PAGES);
        $chosen = $request->query('courseId');

        return new Response($this->views->make('portal.teaching.applyToTeach', [
            'title' => self::TITLE,
            'choices' => CourseToTeach::choices($courses),
            'chosen' => is_string($chosen) ? $chosen : '',
            'faults' => FormFaults::fromSession($this->session),
            'form' => ApplyToTeach::FORM,
            'action' => $this->urls->route('portal.teaching.applications.send'),
            'back' => $this->urls->route('portal.classes'),
            'idempotencyKey' => $this->keys->forForm($request, ApplyToTeach::FORM),
        ])->render());
    }
}
