<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Programs\PictureInput;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Portal\PortalResponses;
use App\Support\Admin\FormFaults;
use App\Support\Ids;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/teaching/programs/{programId}/text`: Edit the program, on the member's side, the page where a
 * person on a program's list of instructors changes its description and its picture, which every class of
 * it shows as its own (`changeProgramText`, `setProgramPicture`, `removeProgramPicture`). It is a page of its
 * own that opens in the modal, from a class's card or from Classes you teach on the Teaching page: the description,
 * with the words that what to bring and wear and the materials go there, the kit's picture field, Remove
 * the picture, and Save ({@see ChangeProgramText}). The query's `eventId` names the class whose card opened
 * it, so the save lands back there; without it the save lands on the Teaching page. Where the program answers that
 * the person is not on its list of instructors (`yours.instructor` null), the fields are drawn disabled
 * with the sentence that only its instructors can edit it. A refusal comes back in the server's words,
 * with what was typed kept, a refusal of the picture beside its field.
 */
final readonly class ShowProgramText
{
    /** The page's title. */
    public const string TITLE = 'Edit the class';

    /** What is said where the person is not on the program's list of instructors. */
    public const string ONLY_INSTRUCTORS = 'Only the program\'s instructors can edit it.';

    /** The query's field that names the class whose card opened the page. */
    public const string FROM_EVENT = 'sessionId';

    /** An id as the API gives one. */
    private const string ID = Ids::REGEX;

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalResponses  $responses  The page when the program cannot be read.
     * @param  UrlGenerator  $urls  Where the form goes, and the way back.
     * @param  Session  $session  What the last sending of the form left.
     * @param  AdminFeedback  $feedback  Whether the description was saved before the picture was refused.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private PortalResponses $responses,
        private UrlGenerator $urls,
        private Session $session,
        private AdminFeedback $feedback,
        private Factory $views,
    ) {}

    /**
     * The class whose card the page was opened from, where the request names one, as an id the API could
     * give; null otherwise.
     *
     * @param  ?string  $sessionId  The id the request names, or null.
     */
    public static function fromEvent(?string $sessionId): ?string
    {
        return $sessionId !== null && preg_match(self::ID, $sessionId) === 1 ? $sessionId : null;
    }

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the class it was opened from in its query.
     * @param  string  $programId  The program.
     */
    public function __invoke(Request $request, string $programId): Response
    {
        $this->access->token();
        $program = $this->pool->readProgram($programId)->answer();
        if ($program instanceof Refusal) {
            return $this->responses->refusedPage($program, 'readProgram', self::TITLE);
        }
        $sessionId = self::fromEvent(is_string($request->query(self::FROM_EVENT)) ? $request->query(self::FROM_EVENT) : null);

        return new Response($this->views->make('portal.teaching.programText', [
            'program' => $program,
            'allowed' => $program->yours?->instructor !== null,
            'faults' => FormFaults::fromSession($this->session),
            'form' => ChangeProgramText::FORM,
            'action' => $this->urls->route('portal.teaching.programs.text.change', ['programId' => $program->id]),
            'back' => $sessionId === null ? $this->urls->route('portal.teaching') : $this->urls->route('portal.teaching.session', ['sessionId' => $sessionId]),
            'sessionId' => $sessionId,
            'othersSaved' => PictureInput::othersSaved($this->feedback),
        ])->render());
    }
}
