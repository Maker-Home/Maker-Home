<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\ApiClient\Session;
use App\Services\Admin\CurrentPerson;
use App\Services\Portal\PortalResponses;
use App\Support\Admin\FormFaults;
use App\Support\Admin\Relationships;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session as SessionStore;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/teaching/{sessionId}/note`: Note, the form with which a session's instructor or host writes its
 * note (docs/design.md EVT-11; answer 7 of the shape), a page of its own that opens in the modal from the
 * card's foot ({@see ShowTeachingCard}), as Links does. The note is shown beneath the program's description,
 * for this session alone; the description and the picture are the program's, which only an admin changes.
 * Save sends the note alone ({@see SetSessionNote}). Where the person may not change the session's note now
 * (`changeSession` through their being its instructor, `events.session.mine.edit`), the page says only that,
 * with the way back, and draws no field. A refusal comes back in the server's words at the field, with what
 * was typed kept and the tag it was sent with.
 */
final readonly class ShowSessionNote
{
    /** The page's title, and the press on the card that opens it. */
    public const string TITLE = 'Note';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first, and whether they may change the note.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalResponses  $responses  The page when the session cannot be read.
     * @param  UrlGenerator  $urls  Where the form goes, and the way back.
     * @param  SessionStore  $sessionStore  What the last sending of the form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private PortalResponses $responses,
        private UrlGenerator $urls,
        private SessionStore $sessionStore,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $sessionId  The session.
     */
    public function __invoke(Request $request, string $sessionId): Response
    {
        $this->access->token();
        $session = $this->pool->readSession($sessionId)->answer();
        if ($session instanceof Refusal) {
            return $this->responses->refusedPage($session, 'readSession', self::TITLE);
        }
        $faults = FormFaults::fromSession($this->sessionStore);

        return new Response($this->views->make('portal.teaching.note', [
            'session' => $session,
            'allowed' => self::allowed($this->access, $session),
            'faults' => $faults,
            'form' => SetSessionNote::FORM,
            'refusal' => $faults->refusalFor(SetSessionNote::FORM),
            'action' => $this->urls->route('portal.teaching.note.set', ['sessionId' => $session->id]),
            'back' => $this->urls->route('portal.teaching.session', ['sessionId' => $session->id]),
        ])->render());
    }

    /**
     * Whether the person may change a session's note: as one the session's read names among its instructors
     * or hosts, for whom it is built in (`events.session.mine.edit`), or as one who may change every session.
     *
     * @param  CurrentPerson  $access  Who is calling.
     * @param  Session  $session  The session, as readSession answered it.
     */
    public static function allowed(CurrentPerson $access, Session $session): bool
    {
        return $access->mayCallAs('changeSession', Relationships::toSession($session, $access->id()));
    }
}
