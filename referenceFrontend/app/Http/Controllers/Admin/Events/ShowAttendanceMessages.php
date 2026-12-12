<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiPool;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\ApiClient\RegistrationInclude;
use App\Http\Controllers\Portal\Registrations\ShowRegistrationMessages;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Kit\NoPermission;
use App\Support\Portal\MessageThread;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/events/{eventId}/attendance/meetings/{meetingId}/registrations/{eventRegistrationId}/messages`:
 * the messages about a registration, as an admin who manages events reads them (docs/design.md EVT-46,
 * `readEventRegistration` with its include `messages`). Messages on the person's sheet of the admin's roster
 * opens it in the dialog. The thread newest first, each message with whom it went to, on which channel and
 * where it stands, as the server gives that to a caller who reads every registration, then "Your message" and
 * Send ({@see SendAttendanceMessage}), which goes to both sides, drawn disabled with the kit's sentence where
 * the admin may not write about registrations.
 */
final readonly class ShowAttendanceMessages
{
    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $responses  The page when the registration cannot be read.
     * @param  CurrentPerson  $person  Who is calling, whose own messages read "You", and whether they may write.
     * @param  IdempotencyKeys  $keys  The key the form carries.
     * @param  OrganizationTime  $organization  The time zone a moment is said in.
     * @param  UrlGenerator  $urls  Where the form goes, and the way back.
     * @param  Session  $session  What the last sending of the form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private AdminResponses $responses,
        private CurrentPerson $person,
        private IdempotencyKeys $keys,
        private OrganizationTime $organization,
        private UrlGenerator $urls,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, for the key the form carries.
     * @param  string  $eventId  The event.
     * @param  string  $meetingId  The meeting the roster shows.
     * @param  string  $eventRegistrationId  The registration.
     */
    public function __invoke(Request $request, string $eventId, string $meetingId, string $eventRegistrationId): Response
    {
        $token = $this->person->token();
        $registration = $this->pool->readEventRegistration($eventRegistrationId, RegistrationInclude::Messages->value)->answer();
        if ($registration instanceof Refusal) {
            return $this->responses->refusedPage($registration, 'readEventRegistration', 'Messages');
        }
        $at = ['eventId' => $eventId, 'meetingId' => $meetingId, 'eventRegistrationId' => $eventRegistrationId];

        return new Response($this->views->make('portal.registrations.messages', [
            'layout' => 'layouts.admin',
            'title' => ShowRegistrationMessages::TITLE.$registration->event->name,
            'line' => 'With '.($registration->person->name ?? 'the person registered'),
            'rows' => MessageThread::rows($registration->included->messages->items ?? [], $token instanceof CurrentToken ? $token->person->id : null, $this->organization->zone()),
            'open' => true,
            'closed' => null,
            'label' => 'Your message',
            'saveDisabled' => $this->person->mayCall('sendRegistrationMessage') ? null : NoPermission::WORDS,
            'faults' => FormFaults::fromSession($this->session),
            'form' => SendAttendanceMessage::FORM,
            'action' => $this->urls->route('admin.events.attendance.messages.send', $at),
            'back' => $this->urls->route('admin.events.attendance.meeting', ['eventId' => $eventId, 'meetingId' => $meetingId]),
            'idempotencyKey' => $this->keys->forForm($request, SendAttendanceMessage::FORM),
        ])->render());
    }
}
