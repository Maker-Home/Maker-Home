<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiPool;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\ApiClient\Relationship;
use App\Http\Controllers\Portal\Registrations\ShowRegistrationMessages;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\PortalResponses;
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
 * `GET /portal/teaching/{eventId}/registrations/{eventRegistrationId}/messages`: the messages about one person's
 * registration for a class the person teaches (docs/design.md EVT-46, W-136, `listEventRegistrationMessages`,
 * `readEvent`). Messages on the person's sheet of the roster opens it in the dialog, and the Reply link of a
 * student's message opens it as a page of its own, a signed-out instructor signing in first. "Messages about
 * {class}, {day}", "With {name}" from the newest message of the person's side, the thread newest first, then
 * "Your reply" and Send ({@see SendTeachingMessage}), drawn disabled with the kit's sentence where the person
 * may not write about the class's registrations. Once the instructor's time for messages has passed the server
 * refuses the thread, and the page says so in its words.
 */
final readonly class ShowTeachingMessages
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first, and whether they may write.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalResponses  $responses  The page when the class or the thread cannot be read.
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
     * @param  string  $eventId  The class.
     * @param  string  $eventRegistrationId  The registration.
     */
    public function __invoke(Request $request, string $eventId, string $eventRegistrationId): Response
    {
        $this->access->token();
        $eventCall = $this->pool->readEvent($eventId);
        $threadCall = $this->pool->listEventRegistrationMessages($eventRegistrationId);
        $event = $eventCall->answer();
        if ($event instanceof Refusal) {
            return $this->responses->refusedPage($event, 'readEvent', 'Messages');
        }
        $thread = $threadCall->answer();
        if ($thread instanceof Refusal) {
            return $this->responses->refusedPage($thread, 'listEventRegistrationMessages', ShowRegistrationMessages::TITLE.$event->title);
        }
        $zone = $this->organization->zone();
        $first = $event->meetings[0] ?? null;
        $token = $this->person->token();
        $with = MessageThread::with($thread->items);

        return new Response($this->views->make('portal.registrations.messages', [
            'title' => ShowRegistrationMessages::TITLE.$event->title.($first === null ? '' : ', '.$first->startsAt->setTimezone($zone)->format('D j M')),
            'line' => $with === null ? null : 'With '.$with,
            'rows' => MessageThread::rows($thread->items, $token instanceof CurrentToken ? $token->person->id : null, $zone),
            'open' => true,
            'closed' => null,
            'label' => 'Your reply',
            'saveDisabled' => $this->access->mayCallAs('sendRegistrationMessage', [Relationship::Instructor]) ? null : NoPermission::WORDS,
            'faults' => FormFaults::fromSession($this->session),
            'form' => SendTeachingMessage::FORM,
            'action' => $this->urls->route('portal.teaching.messages.send', ['eventId' => $eventId, 'eventRegistrationId' => $eventRegistrationId]),
            'back' => $this->urls->route('portal.teaching.class', ['eventId' => $eventId]),
            'idempotencyKey' => $this->keys->forForm($request, SendTeachingMessage::FORM),
        ])->render());
    }
}
