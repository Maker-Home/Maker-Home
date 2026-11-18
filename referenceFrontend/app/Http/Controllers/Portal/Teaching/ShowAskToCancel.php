<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Portal\PortalAnswers;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/teaching/{eventId}/changeRequests/cancel`: Ask to cancel, the form an instructor asks for a
 * class they teach to be canceled with (docs/design.md EVT-11, POR-12), a page of its own that opens in
 * the modal: Reason, and Send request ({@see RequestChange}). A refusal comes back in the server's words,
 * with what was typed kept.
 */
final readonly class ShowAskToCancel
{
    /** The page's title. */
    public const string TITLE = 'Ask to cancel';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalAnswers  $answers  The page when the class cannot be read.
     * @param  IdempotencyKeys  $keys  The key the form carries, so a second press asks once.
     * @param  UrlGenerator  $urls  Where the form goes, and the way back.
     * @param  Session  $session  What the last sending of the form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalAnswers $answers,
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
        $event = $this->api->readEvent($eventId);
        if ($event instanceof Refusal) {
            return $this->answers->refusedPage($event, 'readEvent', self::TITLE);
        }

        return new Response($this->views->make('portal.teaching.askToCancel', [
            'event' => $event,
            'faults' => FormFaults::fromSession($this->session),
            'form' => RequestChange::CANCEL_FORM,
            'action' => $this->urls->route('portal.teaching.changeRequests.send', ['eventId' => $event->id]),
            'back' => $this->urls->route('portal.teaching.class', ['eventId' => $event->id]),
            'idempotencyKey' => $this->keys->forForm($request, RequestChange::CANCEL_FORM),
        ])->render());
    }
}
