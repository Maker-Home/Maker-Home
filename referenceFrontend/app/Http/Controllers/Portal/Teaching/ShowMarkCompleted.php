<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Portal\PortalResponses;
use App\Services\Sessions\RosterCompletion;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /portal/teaching/{sessionId}/registrations/{registrationId}/completion`:
 * Mark completed on a class's roster where its program grants more than one certification (docs/design.md
 * POR-12, EVT-10, CERT-3): which of them the person earned, every one ticked to start with
 * ({@see RosterCompletion}). It is sent to {@see MarkCompleted}. The class is read as the roster reads it
 * (`readSession`).
 */
final readonly class ShowMarkCompleted
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RosterCompletion  $completion  The form.
     * @param  PortalResponses  $responses  The page when the class cannot be read.
     * @param  UrlGenerator  $urls  The form's address and the roster's.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private RosterCompletion $completion,
        private PortalResponses $responses,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The page's request, with what the last sending of its form left.
     * @param  string  $sessionId  The class.
     * @param  string  $registrationId  The registration.
     *
     * @throws NotFoundHttpException For a registration that is not a confirmed one of the class.
     */
    public function __invoke(Request $request, string $sessionId, string $registrationId): Response
    {
        $this->access->token();
        $session = $this->pool->readSession($sessionId)->answer();
        if ($session instanceof Refusal) {
            return $this->responses->refusedPage($session, 'readSession', RosterCompletion::TITLE);
        }
        $at = ['sessionId' => $sessionId, 'registrationId' => $registrationId];

        return $this->completion->page(
            $request,
            $session,
            $registrationId,
            $this->urls->route('portal.teaching.completion', $at),
            $this->urls->route('portal.teaching.session', ['sessionId' => $sessionId]),
            'layouts.portal',
        );
    }
}
