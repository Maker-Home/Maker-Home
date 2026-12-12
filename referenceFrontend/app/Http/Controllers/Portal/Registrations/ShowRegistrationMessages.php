<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Registrations;

use App\ApiClient\ApiPool;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\ApiClient\RegistrationInclude;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\PortalResponses;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\MessageThread;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/registrations/{eventRegistrationId}/messages`: the messages about a registration, between the
 * person's side and the class's instructors (docs/design.md EVT-46, W-136, `readEventRegistration` with its
 * include `messages`). Message the instructor on a person's registrations, a child's and the class's page
 * opens it in the modal, and a notice's link opens it as a page of its own. "Messages about {class}", the
 * thread newest first, each with who wrote it, when and its words, then "Your message" and Send
 * ({@see SendRegistrationMessage}). Once the class's time for messages has passed the page says "Messages
 * closed {day}." in the form's place and draws no Send. A registration of someone else's is answered by the
 * API as one that does not exist. The form carries its own key, so a second press sends once.
 */
final readonly class ShowRegistrationMessages
{
    /** The title, before the class's name. */
    public const string TITLE = 'Messages about ';

    /** The most characters a message holds, as the server takes it. */
    public const int MOST = 4000;

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalResponses  $responses  The page when the registration cannot be read.
     * @param  PortalPerson  $person  Who is signed in, whose own messages read "You".
     * @param  IdempotencyKeys  $keys  The key the form carries.
     * @param  OrganizationTime  $organization  The time zone a moment is said in.
     * @param  UrlGenerator  $urls  Where the form goes, and the way back.
     * @param  Session  $session  What the last sending of the form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private PortalResponses $responses,
        private PortalPerson $person,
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
     * @param  string  $eventRegistrationId  The registration, from the path.
     */
    public function __invoke(Request $request, string $eventRegistrationId): Response
    {
        $this->access->token();
        $registration = $this->pool->readEventRegistration($eventRegistrationId, RegistrationInclude::Messages->value)->answer();
        if ($registration instanceof Refusal) {
            return $this->responses->refusedPage($registration, 'readEventRegistration', 'Messages');
        }
        $zone = $this->organization->zone();
        $token = $this->person->token();
        $closed = ! $registration->mayMessage && $registration->mayMessageUntil !== null && $registration->mayMessageUntil <= new \DateTimeImmutable;

        return new Response($this->views->make('portal.registrations.messages', [
            'title' => self::TITLE.$registration->event->name,
            'line' => null,
            'rows' => MessageThread::rows($registration->included->messages->items ?? [], $token instanceof CurrentToken ? $token->person->id : null, $zone),
            'open' => $registration->mayMessage,
            'closed' => $closed && $registration->mayMessageUntil !== null ? MessageThread::closed($registration->mayMessageUntil, $zone) : null,
            'label' => 'Your message',
            'saveDisabled' => null,
            'faults' => FormFaults::fromSession($this->session),
            'form' => SendRegistrationMessage::FORM,
            'action' => $this->urls->route('portal.registrations.messages.send', ['eventRegistrationId' => $registration->id]),
            'back' => $this->urls->route('portal.registrations'),
            'idempotencyKey' => $this->keys->forForm($request, SendRegistrationMessage::FORM),
        ])->render());
    }
}
