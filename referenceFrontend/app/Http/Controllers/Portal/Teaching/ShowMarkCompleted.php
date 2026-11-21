<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Events\RosterCompletion;
use App\Services\Portal\PortalAnswers;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /portal/teaching/{eventId}/meetings/{meetingId}/registrations/{eventRegistrationId}/completion`:
 * Mark completed on a class's roster where its course grants more than one certification (docs/design.md
 * POR-12, EVT-10, CERT-3): which of them the person earned, every one ticked to start with
 * ({@see RosterCompletion}). It is sent to {@see MarkCompleted}. The class is read as the roster reads it
 * (`readEvent`).
 */
final readonly class ShowMarkCompleted
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  RosterCompletion  $completion  The form.
     * @param  PortalAnswers  $answers  The page when the class cannot be read.
     * @param  UrlGenerator  $urls  The form's address and the roster's.
     */
    public function __construct(
        private ApiClient $api,
        private RosterCompletion $completion,
        private PortalAnswers $answers,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The page's request, with what the last sending of its form left.
     * @param  string  $eventId  The class.
     * @param  string  $meetingId  The meeting the roster shows.
     * @param  string  $eventRegistrationId  The registration.
     *
     * @throws NotFoundHttpException For a registration that is not a confirmed one of the class.
     */
    public function __invoke(Request $request, string $eventId, string $meetingId, string $eventRegistrationId): Response
    {
        $event = $this->api->readEvent($eventId);
        if ($event instanceof Refusal) {
            return $this->answers->refusedPage($event, 'readEvent', RosterCompletion::TITLE);
        }
        $at = ['eventId' => $eventId, 'meetingId' => $meetingId, 'eventRegistrationId' => $eventRegistrationId];

        return $this->completion->page(
            $request,
            $event,
            $eventRegistrationId,
            $this->urls->route('portal.teaching.completion', $at),
            $this->urls->route('portal.teaching.meeting', ['eventId' => $eventId, 'meetingId' => $meetingId]),
            'layouts.portal',
        );
    }
}
