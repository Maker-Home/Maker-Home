<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\Session;
use App\ApiClient\SessionRange;
use App\Services\Admin\CurrentPerson;
use App\Services\Portal\PortalResponses;
use App\Support\Admin\FormFaults;
use App\Support\Admin\RecordTags;
use App\Support\Sessions\SessionLinkRows;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session as SessionStore;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/teaching/{sessionId}/links`: Links, the form an instructor sets the links of a class they teach
 * with (docs/design.md EVT-11, POR-12), a page of its own that opens in the modal from the card's foot
 * ({@see ShowTeachingCard}). It shows the program's documents, read only, since no instructor changes them,
 * then lists the class's own links, each with Edit, Remove, and Move up and Move down where there are two or
 * more, and Add link under them, twenty at most ({@see self::MOST}); Save sends the list whole
 * ({@see SetSessionLinks}). For a class of a run, as the class's answer says it is (`inRun`), the form
 * leads with the three choices: This session, This and following sessions, All sessions. Where the class's answer
 * says the person may not set its links now (`yours.maySetLinks`), the page says only that, with the way
 * back, and draws no field.
 *
 * A refusal comes back in the server's words: at the row's field it names, under the rows where it names
 * the list, at the choice where it names `range` or refuses a range the person does not teach all of, and
 * above the form otherwise, with what was typed kept and the tag it was sent with ({@see RecordTags}).
 */
final readonly class ShowSessionLinks
{
    /** The page's title, and the press on the card that opens it. */
    public const string TITLE = 'Links';

    /** The most links a class lists, as the server takes them. */
    public const int MOST = SessionLinkRows::MOST;

    /** What Add link says where the class has as many as it may. */
    public const string MOST_WORDS = 'A class can have 20 links at most.';

    /** The line over the program's documents. */
    public const string PROGRAM_DOCUMENTS = 'Only an admin can change the program\'s documents.';

    /** The line over the program's links. */
    public const string PROGRAM_LINKS = 'Only an admin can change the program\'s links.';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalResponses  $responses  The page when the class cannot be read.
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
     * @param  string  $sessionId  The class.
     */
    public function __invoke(Request $request, string $sessionId): Response
    {
        $this->access->token();
        $session = $this->pool->readSession($sessionId)->answer();
        if ($session instanceof Refusal) {
            return $this->responses->refusedPage($session, 'readSession', self::TITLE);
        }
        $faults = FormFaults::fromSession($this->sessionStore);
        $ofRun = $session->inRun === true;
        $chosen = self::chosenRange($request, $faults);
        $refusal = $faults->refusalFor(SetSessionLinks::FORM);
        $rangeFault = $faults->fieldFor(SetSessionLinks::FORM, SetSessionLinks::RANGE);
        if ($ofRun && $rangeFault === null && $chosen !== SessionRange::ThisSession && $refusal?->knownCode() === RefusalCode::PermissionMissing) {
            $rangeFault = $refusal->message;
            $refusal = null;
        }

        return new Response($this->views->make('portal.teaching.links', [
            'session' => $session,
            'allowed' => $session->yours?->maySetLinks === true,
            'faults' => $faults,
            'form' => SetSessionLinks::FORM,
            'refusal' => $refusal,
            'rows' => self::rows($request, $session),
            'ofRun' => $ofRun,
            'chosen' => $chosen,
            'rangeFault' => $rangeFault,
            'action' => $this->urls->route('portal.teaching.links.set', ['sessionId' => $session->id]),
            'back' => $this->urls->route('portal.teaching.session', ['sessionId' => $session->id]),
        ])->render());
    }

    /**
     * The rows the form draws, by their place: what was sent where the form is drawn again from it, after a
     * refusal or a press of Add or Remove with script off, and the class's links otherwise, each numbered by
     * its place in the list.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  Session  $session  The class.
     * @return array<int, array{title: string, url: string, position: string}>
     */
    public static function rows(Request $request, Session $session): array
    {
        if (RecordTags::keptFromSending($request, SetSessionLinks::FORM)) {
            $sent = $request->old(SetSessionLinks::FIELD);

            return SessionLinkRows::ofSent(is_array($sent) ? $sent : []);
        }

        return SessionLinkRows::ofLinks($session->links);
    }

    /**
     * Which sessions the form was last sent for: the choice sent where the form is drawn again from it, and
     * This session otherwise.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  FormFaults  $faults  What the last sending of the form left.
     */
    private static function chosenRange(Request $request, FormFaults $faults): SessionRange
    {
        $sent = $faults->form === SetSessionLinks::FORM ? $request->old(SetSessionLinks::RANGE) : null;

        return (is_string($sent) ? SessionRange::tryFrom($sent) : null) ?? SessionRange::ThisSession;
    }
}
