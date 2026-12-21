<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Portal\PortalResponses;
use App\Services\Portal\TeachingWalkIns;
use App\Support\Admin\FormFaults;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Session\Store;

/**
 * `GET /portal/teaching/{sessionId}/walk-in`: the session walk-in of a class (docs/design.md EVT-40, POR-12), which
 * the card's Walk-in, and Add a walk-in under a scan's answer ({@see ShowScan}), open in the kit's modal, a page of
 * its own with script off: the code panel of the code this browser keeps for the class, in its state, or a code
 * made as the page opens where none is kept ({@see TeachingWalkIns::page()}), with New code, Add another walk-in
 * ({@see AddWalkIn}), which come back here, and the box's Close, back to the card, which keeps the code. Every
 * read drops the secret of a code kept past the moment it runs out.
 */
final readonly class ShowWalkIn
{
    /** The page's title. */
    public const string TITLE = 'Walk-in';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalResponses  $responses  The page when the class cannot be read.
     * @param  TeachingWalkIns  $walkIns  The session walk-in.
     * @param  UrlGenerator  $urls  The card's address.
     * @param  Store  $sessionStore  A refusal of the last press of New code or Add another walk-in.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private PortalResponses $responses,
        private TeachingWalkIns $walkIns,
        private UrlGenerator $urls,
        private Store $sessionStore,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, for the key New code carries.
     * @param  string  $sessionId  The class.
     */
    public function __invoke(Request $request, string $sessionId): Response
    {
        $this->access->token();
        $this->walkIns->dropRunOut();
        $session = $this->pool->readSession($sessionId)->answer();
        if ($session instanceof Refusal) {
            return $this->responses->refusedPage($session, 'readSession', self::TITLE);
        }

        return new Response($this->views->make('portal.teaching.walkIn', [
            'title' => self::TITLE,
            'line' => $session->title,
            'back' => $this->urls->route('portal.teaching.session', ['sessionId' => $sessionId]),
            'walkIn' => $this->walkIns->page($request, $session, FormFaults::fromSession($this->sessionStore)->refusalFor(TeachingWalkIns::FORM)),
        ])->render());
    }
}
