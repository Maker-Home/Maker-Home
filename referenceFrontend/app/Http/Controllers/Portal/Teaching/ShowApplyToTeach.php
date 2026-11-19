<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Portal\PortalAnswers;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /portal/teaching/applications/new?courseId=`: I can teach that!, from a card of "Courses that need
 * teachers" (docs/design.md EVT-41, POR-12), a page of its own that opens in the modal. The query names
 * one course, and a page asked without one is not found. Under the title, the course's name
 * (`readCourse`). One field, What you know about it, required, and Submit ({@see ApplyToTeach}). A
 * refusal comes back at the top and at the field, in the server's words, what was typed kept. The form
 * carries its key, so a second press applies once.
 */
final readonly class ShowApplyToTeach
{
    /** The page's title. */
    public const string TITLE = 'I can teach that!';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalAnswers  $answers  The page when the course cannot be read.
     * @param  IdempotencyKeys  $keys  The key the form carries.
     * @param  UrlGenerator  $urls  Where the form goes, and the way back.
     * @param  Session  $session  What the last sending of the form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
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
        $courseId = $request->query('courseId');
        if (! is_string($courseId) || preg_match('/^[A-Za-z0-9]{22}$/', $courseId) !== 1) {
            throw new NotFoundHttpException;
        }
        $course = $this->api->readCourse($courseId);
        if ($course instanceof Refusal) {
            return $this->answers->refusedPage($course, 'readCourse', self::TITLE);
        }

        return new Response($this->views->make('portal.teaching.applyToTeach', [
            'title' => self::TITLE,
            'line' => $course->name,
            'courseId' => $courseId,
            'faults' => FormFaults::fromSession($this->session),
            'form' => ApplyToTeach::FORM,
            'action' => $this->urls->route('portal.teaching.applications.send'),
            'back' => $this->urls->route('portal.teaching'),
            'idempotencyKey' => $this->keys->forForm($request, ApplyToTeach::FORM),
        ])->render());
    }
}
