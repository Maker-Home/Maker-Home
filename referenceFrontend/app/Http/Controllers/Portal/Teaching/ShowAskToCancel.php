<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Portal\PortalResponses;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/teaching/{sessionId}/change-requests/cancel`: Ask to cancel, the form an instructor asks for a
 * class they teach to be canceled with (docs/design.md EVT-11, POR-12), a page of its own that opens in
 * the modal: Reason, and Send request ({@see RequestChange}). Where the session answers that a change by
 * this person would be made at once (`yours.mayMoveOrCancel`), the page is Cancel this class and its
 * button Cancel class, and the form says so to {@see RequestChange}. A refusal comes back in the server's
 * words, with what was typed kept.
 */
final readonly class ShowAskToCancel
{
    /** The page's title. */
    public const string TITLE = 'Ask to cancel';

    /** The page's title where the cancel would be made at once. */
    public const string TITLE_AT_ONCE = 'Cancel this class';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalResponses  $responses  The page when the class cannot be read.
     * @param  IdempotencyKeys  $keys  The key the form carries, so a second press asks once.
     * @param  UrlGenerator  $urls  Where the form goes, and the way back.
     * @param  Session  $sessionStore  What the last sending of the form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private PortalResponses $responses,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
        private Session $sessionStore,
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

        $atOnce = $session->yours?->mayMoveOrCancel === true;

        return new Response($this->views->make('portal.teaching.askToCancel', [
            'session' => $session,
            'title' => $atOnce ? self::TITLE_AT_ONCE : self::TITLE,
            'save' => $atOnce ? 'Cancel class' : 'Send request',
            'atOnce' => $atOnce,
            'faults' => FormFaults::fromSession($this->sessionStore),
            'form' => RequestChange::CANCEL_FORM,
            'action' => $this->urls->route('portal.teaching.changeRequests.send', ['sessionId' => $session->id]),
            'back' => $this->urls->route('portal.teaching.session', ['sessionId' => $session->id]),
            'idempotencyKey' => $this->keys->forForm($request, RequestChange::CANCEL_FORM),
        ])->render());
    }
}
