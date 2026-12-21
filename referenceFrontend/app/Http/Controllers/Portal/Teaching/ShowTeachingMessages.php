<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiClient;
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
 * `GET /portal/teaching/{sessionId}/registrations/{registrationId}/messages`: the messages about one person's
 * registration for a class the person teaches (docs/design.md EVT-46, W-136, `listRegistrationMessages`,
 * `readSession`). Messages on the person's sheet of the roster opens it in the same dialog as the sheet, the
 * badge of their row in the kit's modal, and the Reply link of a student's message opens it as a page of its
 * own, a signed-out instructor signing in first. Its route is the page the modal loads and the one the email's
 * Reply link opens. It stays in the modal, so a message sent draws the thread
 * again there, and the roster under it is redrawn when the modal closes. "Messages about {class}, {day}",
 * "With {name}" from the newest message of the person's side, the thread newest first, then the box, labelled
 * Message where nobody has written yet and Reply otherwise, and Send ({@see SendTeachingMessage}), drawn disabled with the kit's sentence where the person
 * may not write about the class's registrations. Once the instructor's time for messages has passed the server
 * refuses the thread, and the page says so in its words. Each read of the thread, a reply's included, since a
 * reply comes back to it, marks it read to the person (`markRegistrationMessagesRead`), so the card counts none
 * of what they have seen as unread; a refusal of the mark changes nothing of the page.
 */
final readonly class ShowTeachingMessages
{
    /** What the box is labelled where nobody has written yet. */
    public const string MESSAGE = 'Message';

    /** What the box is labelled once the thread holds a message. */
    public const string REPLY = 'Reply';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first, and whether they may write.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  ApiClient  $api  Marks the thread read.
     * @param  PortalResponses  $responses  The page when the class or the thread cannot be read.
     * @param  PortalPerson  $person  Who is signed in, whose own messages read "You".
     * @param  IdempotencyKeys  $keys  The key the form carries.
     * @param  OrganizationTime  $organization  The time zone a moment is said in.
     * @param  UrlGenerator  $urls  Where the form goes, and the way back.
     * @param  Session  $sessionStore  What the last sending of the form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private ApiClient $api,
        private PortalResponses $responses,
        private PortalPerson $person,
        private IdempotencyKeys $keys,
        private OrganizationTime $organization,
        private UrlGenerator $urls,
        private Session $sessionStore,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, for the key the form carries.
     * @param  string  $sessionId  The class.
     * @param  string  $registrationId  The registration.
     */
    public function __invoke(Request $request, string $sessionId, string $registrationId): Response
    {
        $this->access->token();
        $sessionCall = $this->pool->readSession($sessionId);
        $threadCall = $this->pool->listRegistrationMessages($registrationId);
        $session = $sessionCall->answer();
        if ($session instanceof Refusal) {
            return $this->responses->refusedPage($session, 'readSession', 'Messages');
        }
        $thread = $threadCall->answer();
        if ($thread instanceof Refusal) {
            return $this->responses->refusedPage($thread, 'listRegistrationMessages', ShowRegistrationMessages::TITLE.$session->title);
        }
        $this->api->markRegistrationMessagesRead($registrationId);
        $zone = $this->organization->zone();
        $token = $this->person->token();
        $with = MessageThread::with($thread->items);

        return new Response($this->views->make('portal.registrations.messages', [
            'title' => ShowRegistrationMessages::TITLE.$session->title.', '.$session->startsAt->setTimezone($zone)->format('D j M'),
            'line' => $with === null ? null : 'With '.$with,
            'rows' => MessageThread::rows($thread->items, $token instanceof CurrentToken ? $token->person->id : null, $zone),
            'open' => true,
            'closed' => null,
            'label' => $thread->items === [] ? self::MESSAGE : self::REPLY,
            'saveDisabled' => $this->access->mayCallAs('sendRegistrationMessage', [Relationship::Instructor]) ? null : NoPermission::WORDS,
            'faults' => FormFaults::fromSession($this->sessionStore),
            'form' => SendTeachingMessage::FORM,
            'action' => $this->urls->route('portal.teaching.messages.send', ['sessionId' => $sessionId, 'registrationId' => $registrationId]),
            'back' => $this->urls->route('portal.teaching.session', ['sessionId' => $sessionId]),
            'idempotencyKey' => $this->keys->forForm($request, SendTeachingMessage::FORM),
            'changes' => true,
        ])->render());
    }
}
