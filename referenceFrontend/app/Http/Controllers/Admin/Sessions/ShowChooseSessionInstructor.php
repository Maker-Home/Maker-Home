<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/sessions/{sessionId}/instructors/choose`: the form that adds an instructor to a class, a
 * choice among its program's instructors not named on it, which Add instructor in the head of the
 * session's card Instructors opens in a modal, and which is a page of its own with script off (EVT-11,
 * EVT-15).
 *
 * It reads the session, for its version tag and, for a session of a run, which sessions the change can
 * reach, and the program's instructors. For a session of a run it first asks which sessions take the
 * person. A refusal of its press is sent back here.
 */
final readonly class ShowChooseSessionInstructor
{
    /** The form's title. */
    public const string TITLE = 'Add an instructor';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  SessionInstructorCard  $card  The instructors offered.
     * @param  AdminResponses  $pages  The page when the API refuses.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private SessionInstructorCard $card,
        private AdminResponses $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $sessionId  The session's id, from the path.
     */
    public function __invoke(Request $request, string $sessionId): Response
    {
        $this->access->token();
        $session = $this->pool->readSession($sessionId)->answer();
        if ($session instanceof Refusal) {
            return $this->pages->refusedPage($session, 'readSession', self::TITLE);
        }

        return new Response($this->views->make('admin.sessions.chooseInstructor', [
            'session' => $session,
            'offered' => $this->card->offered($session),
            'etag' => RecordTags::forForm($request, SessionInstructorCard::FORM, $session->etag),
        ])->render());
    }
}
