<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\Services\Admin\CurrentPerson;
use App\Services\Sessions\RosterCompletion;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /portal/teaching/{sessionId}/registrations/{registrationId}/did-not-complete`:
 * Did not complete on a class's roster (docs/design.md POR-12, EVT-10), which the person's sheet opens: the
 * note for whoever teaches them next ({@see RosterCompletion::notCompletedPage()}). It is sent to
 * {@see MarkNotCompleted}.
 */
final readonly class ShowMarkNotCompleted
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  RosterCompletion  $completion  The form.
     * @param  UrlGenerator  $urls  The form's address and the roster's.
     */
    public function __construct(
        private CurrentPerson $access,
        private RosterCompletion $completion,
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
        $at = ['sessionId' => $sessionId, 'registrationId' => $registrationId];

        return $this->completion->notCompletedPage(
            $request,
            $sessionId,
            $registrationId,
            $this->urls->route('portal.teaching.notCompleted', $at),
            $this->urls->route('portal.teaching.session', ['sessionId' => $sessionId]),
            'layouts.portal',
        );
    }
}
