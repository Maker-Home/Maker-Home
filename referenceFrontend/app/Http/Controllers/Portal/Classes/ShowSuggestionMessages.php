<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Classes;

use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\PortalResponses;
use App\Services\Portal\SuggestionThreads;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\MessageThread;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /portal/classes/suggestions/{sessionRequestId}/messages`: the messages about a class the person suggested,
 * between them and the stewards of its area (docs/design.md EVT-17, EVT-46, `listSessionRequestMessages`). Message
 * the steward on the Classes page opens it in the modal, and a notice's link opens it as a page of its own.
 * "Messages about {suggestion}", the thread newest first, each with who wrote it, when and its words, then "Your
 * message" and Send ({@see SendSuggestionMessage}). A closed suggestion keeps its thread to read and draws no box
 * and no Send, and one whose area has no steward now says "This area has no steward yet." in their place. A
 * suggestion of someone else's is answered as one that does not exist. The form carries its own
 * key, so a second press sends once.
 */
final readonly class ShowSuggestionMessages
{
    /** The title, before the suggestion's name. */
    public const string TITLE = 'Messages about ';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  PortalPerson  $person  Who is signed in, whose own messages read "You".
     * @param  SuggestionThreads  $threads  The suggestion and its messages.
     * @param  PortalResponses  $responses  The page when the thread cannot be read.
     * @param  IdempotencyKeys  $keys  The key the form carries.
     * @param  OrganizationTime  $organization  The time zone a moment is said in.
     * @param  UrlGenerator  $urls  Where the form goes, and the way back.
     * @param  Session  $session  What the last sending of the form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private PortalPerson $person,
        private SuggestionThreads $threads,
        private PortalResponses $responses,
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
     * @param  string  $sessionRequestId  The suggestion, from the path.
     *
     * @throws NotFoundHttpException Where the person has no suggestion of that id.
     */
    public function __invoke(Request $request, string $sessionRequestId): Response
    {
        $this->access->token();
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->responses->refusedPage($token ?? PortalRefusals::unreadable(), 'readCurrentToken', 'Messages');
        }
        $suggestion = $this->threads->suggestion($sessionRequestId, $token->person->id);
        if ($suggestion instanceof Refusal) {
            return $this->responses->refusedPage($suggestion, 'listPersonSessionRequests', 'Messages');
        }
        if ($suggestion === null) {
            throw new NotFoundHttpException;
        }
        $messages = $this->threads->messages($sessionRequestId);
        if ($messages instanceof Refusal) {
            return $this->responses->refusedPage($messages, 'listSessionRequestMessages', 'Messages');
        }
        $open = SuggestionThreads::open($suggestion) && $suggestion->mayMessage;

        return new Response($this->views->make('portal.registrations.messages', [
            'title' => self::TITLE.($suggestion->suggestion->name ?? ''),
            'line' => $suggestion->suggestion?->area !== null ? 'With the stewards of '.$suggestion->suggestion->area->name : null,
            'rows' => MessageThread::suggestionRows($messages, $token->person->id, $this->organization->zone()),
            'open' => $open,
            'closed' => match (true) {
                $open => null,
                SuggestionThreads::open($suggestion) => MessageThread::NO_STEWARD,
                default => 'This suggestion is closed. Its messages stay here to read.',
            },
            'label' => 'Your message',
            'saveDisabled' => null,
            'faults' => FormFaults::fromSession($this->session),
            'form' => SendSuggestionMessage::FORM,
            'action' => $this->urls->route('portal.classes.suggestions.messages.send', ['sessionRequestId' => $sessionRequestId]),
            'back' => $this->urls->route('portal.classes'),
            'idempotencyKey' => $this->keys->forForm($request, SendSuggestionMessage::FORM),
        ])->render());
    }
}
