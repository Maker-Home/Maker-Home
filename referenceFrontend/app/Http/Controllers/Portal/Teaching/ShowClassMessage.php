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
 * `GET /portal/teaching/{eventId}/message`: Message the class, the form an instructor writes to the people
 * registered for a class they teach with (docs/design.md EVT-11, POR-12), a page of its own that opens in
 * the modal from the card's foot ({@see ShowTeachingCard}). It says who it goes to and how, then asks
 * Subject and Message, and Send ({@see SendClassMessage}). It asks nothing of the server but the class:
 * the server names the people when the form is sent. A refusal comes back in the server's words, at its
 * field or above the form, with what was typed kept. The form carries its own key, the same one again
 * after a sending whose outcome is not known, so a second press sends once.
 */
final readonly class ShowClassMessage
{
    /** The page's title. */
    public const string TITLE = 'Message the class';

    /** The most characters Subject takes, as the server takes it. */
    public const int SUBJECT_LENGTH = 200;

    /** The most characters Message takes, as the server takes it. */
    public const int BODY_LENGTH = 3700;

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalResponses  $responses  The page when the class cannot be read.
     * @param  IdempotencyKeys  $keys  The key the form carries, so a second press sends once.
     * @param  UrlGenerator  $urls  Where the form goes, and the way back.
     * @param  Session  $session  What the last sending of the form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private PortalResponses $responses,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $eventId  The class.
     */
    public function __invoke(Request $request, string $eventId): Response
    {
        $this->access->token();
        $event = $this->pool->readEvent($eventId)->answer();
        if ($event instanceof Refusal) {
            return $this->responses->refusedPage($event, 'readEvent', self::TITLE);
        }

        return new Response($this->views->make('portal.teaching.message', [
            'event' => $event,
            'title' => self::TITLE,
            'faults' => FormFaults::fromSession($this->session),
            'form' => SendClassMessage::FORM,
            'action' => $this->urls->route('portal.teaching.message.send', ['eventId' => $event->id]),
            'back' => $this->urls->route('portal.teaching.class', ['eventId' => $event->id]),
            'idempotencyKey' => $this->keys->forForm($request, SendClassMessage::FORM),
        ])->render());
    }
}
