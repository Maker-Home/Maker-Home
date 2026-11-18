<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Events\RosterIdentityCheck;
use App\Services\Portal\PortalAnswers;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /portal/teaching/{eventId}/meetings/{meetingId}/registrations/{eventRegistrationId}/identityCheck`,
 * and `/orientationPhoto` beside it: Check ID and Photo on a class's roster (docs/design.md POR-12,
 * CERT-15, MEM-18), the one form's page ({@see RosterIdentityCheck}), sent to {@see IdentityCheckMarks}. The class is read as the roster reads it (`readEvent`).
 */
final readonly class ShowIdentityCheck
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  RosterIdentityCheck  $form  The form.
     * @param  PortalAnswers  $answers  The page when the class cannot be read.
     * @param  UrlGenerator  $urls  The form's address and the roster's.
     */
    public function __construct(
        private ApiClient $api,
        private RosterIdentityCheck $form,
        private PortalAnswers $answers,
        private UrlGenerator $urls,
    ) {}

    /**
     * Check ID.
     *
     * @param  Request  $request  The request, for the form's key.
     * @param  string  $eventId  The class.
     * @param  string  $meetingId  The meeting the roster shows.
     * @param  string  $eventRegistrationId  The registration.
     *
     * @throws NotFoundHttpException For a registration that is not a confirmed one of the class, or a class with no ID check step.
     */
    public function check(Request $request, string $eventId, string $meetingId, string $eventRegistrationId): Response
    {
        return $this->page($request, $eventId, $meetingId, $eventRegistrationId, false);
    }

    /**
     * Photo: the form with the photo alone.
     *
     * @param  Request  $request  The request.
     * @param  string  $eventId  The class.
     * @param  string  $meetingId  The meeting the roster shows.
     * @param  string  $eventRegistrationId  The registration.
     *
     * @throws NotFoundHttpException For a registration that is not a confirmed one of the class, or a class with no ID check step.
     */
    public function photo(Request $request, string $eventId, string $meetingId, string $eventRegistrationId): Response
    {
        return $this->page($request, $eventId, $meetingId, $eventRegistrationId, true);
    }

    /**
     * The page.
     *
     * @param  Request  $request  The request.
     * @param  string  $eventId  The class.
     * @param  string  $meetingId  The meeting the roster shows.
     * @param  string  $eventRegistrationId  The registration.
     * @param  bool  $photoAlone  Whether it is Photo.
     *
     * @throws NotFoundHttpException For a registration that is not a confirmed one of the class, or a class with no ID check step.
     */
    private function page(Request $request, string $eventId, string $meetingId, string $eventRegistrationId, bool $photoAlone): Response
    {
        $event = $this->api->readEvent($eventId);
        $title = $photoAlone ? RosterIdentityCheck::PHOTO_TITLE : RosterIdentityCheck::CHECK_TITLE;
        if ($event instanceof Refusal) {
            return $this->answers->refusedPage($event, 'readEvent', $title);
        }
        $at = ['eventId' => $eventId, 'meetingId' => $meetingId, 'eventRegistrationId' => $eventRegistrationId];

        return $this->form->page(
            $request,
            $event,
            $eventRegistrationId,
            $photoAlone,
            $this->urls->route($photoAlone ? 'portal.teaching.orientationPhoto' : 'portal.teaching.identityCheck', $at),
            $this->urls->route('portal.teaching.meeting', ['eventId' => $eventId, 'meetingId' => $meetingId]),
            'layouts.portal',
        );
    }
}
