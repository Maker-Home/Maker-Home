<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Demand;

use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Portal\SuggestionThreads;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\MessageThread;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/demand/suggestions/{sessionRequestId}/messages`: the messages about a class suggestion, which the
 * stewards of its area write to the person who suggested it (docs/design.md EVT-17, EVT-46,
 * `listSessionRequestMessages`), for a steward of its area and an admin who manages sessions. Message the steward on
 * the Suggestions tab opens it in a modal, and a notice's link opens it as a page of its own: the thread newest
 * first, then "Your message" and Send ({@see SendSuggestionMessage}). A closed suggestion keeps its thread to
 * read and draws no box and no Send. A suggestion the caller may not list is answered as one that does not exist.
 */
final readonly class ShowSuggestionMessages
{
    /** The title, before the suggestion's name. */
    public const string TITLE = 'Messages about ';

    /**
     * @param  CurrentPerson  $person  Who is calling, whose own messages read "You".
     * @param  SuggestionThreads  $threads  The suggestion and its messages.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  IdempotencyKeys  $keys  The key the form carries.
     * @param  OrganizationTime  $organization  The time zone a moment is said in.
     * @param  UrlGenerator  $urls  Where the form goes, and the way back.
     * @param  Session  $session  What the last sending of the form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $person,
        private SuggestionThreads $threads,
        private AdminResponses $pages,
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
     * @throws NotFoundHttpException Where no suggestion the caller may list has that id.
     */
    public function __invoke(Request $request, string $sessionRequestId): Response
    {
        $unopened = $this->pages->unlessRoleGrants('listSessionRequestMessages', 'Messages');
        if ($unopened !== null) {
            return $unopened;
        }
        $suggestion = $this->threads->suggestion($sessionRequestId);
        if ($suggestion instanceof Refusal) {
            return $this->pages->refusedPage($suggestion, 'listSessionRequests', 'Messages');
        }
        if ($suggestion === null) {
            throw new NotFoundHttpException;
        }
        $messages = $this->threads->messages($sessionRequestId);
        if ($messages instanceof Refusal) {
            return $this->pages->refusedPage($messages, 'listSessionRequestMessages', 'Messages');
        }
        $token = $this->person->token();
        $open = SuggestionThreads::open($suggestion);

        return new Response($this->views->make('portal.registrations.messages', [
            'layout' => 'layouts.admin',
            'title' => self::TITLE.($suggestion->suggestion->name ?? ''),
            'line' => $suggestion->person !== null ? 'With '.$suggestion->person->name : null,
            'rows' => MessageThread::suggestionRows($messages, $token instanceof CurrentToken ? $token->person->id : null, $this->organization->zone()),
            'open' => $open,
            'closed' => $open ? null : 'This suggestion is closed. Its messages stay here to read.',
            'label' => 'Your message',
            'saveDisabled' => null,
            'faults' => FormFaults::fromSession($this->session),
            'form' => SendSuggestionMessage::FORM,
            'action' => $this->urls->route('admin.demand.suggestions.messages.send', ['sessionRequestId' => $sessionRequestId]),
            'back' => $this->urls->route(ShowSessionRequests::SUGGESTIONS),
            'idempotencyKey' => $this->keys->forForm($request, SendSuggestionMessage::FORM),
        ])->render());
    }
}
