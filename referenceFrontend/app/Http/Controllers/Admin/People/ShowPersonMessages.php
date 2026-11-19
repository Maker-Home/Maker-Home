<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\PersonInclude;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/messages`: the Messages tab of one person's page (docs/design.md ADM-2,
 * MSG-8, SLK-2): the messages sent to the person, newest first, and each channel that reaches them with
 * whether it works. The record is read with the include `messages`, the first ten, which the answer says
 * whether this caller may be given; a later page (`messagesCursor`) is read from listPersonMessages, ten at
 * a time, where the read gave the first. The channels are the record's contact points, each chat account
 * named by its chat service as the record names it, so the page reads nothing more when it opens (R582):
 * the chat services are read by the form that links a chat account. Link chat account and Unlink are
 * offered to a caller who may link one. A person the caller may not see is the API's refusal, as on the
 * Overview.
 */
final readonly class ShowPersonMessages
{
    /** The query's name of the messages' cursor. */
    public const string CURSOR = 'messagesCursor';

    /** The part Link chat account's save and Unlink redraw in place (public/assets/parts.js): the Channels card. */
    public const string CHANNELS = 'personChannels';

    /** How many messages a page shows, as the include gives them. */
    private const int PAGE = 10;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the caller may do.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  RefusalsForPeople  $refusals  Makes a later page's refusal fit to show.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the messages' cursor in its query.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        $cursor = $request->query(self::CURSOR);
        $cursor = is_string($cursor) && $cursor !== '' ? $cursor : null;
        $person = $this->api->readPerson($personId, PersonInclude::Messages->value);
        if ($person instanceof Refusal) {
            return $this->pages->refusedPage($person, 'readPerson', 'Messages');
        }
        $messages = ShowPerson::included($person, PersonInclude::Messages, $person->included?->messages);
        if ($cursor !== null && $messages !== null) {
            $later = $this->api->listPersonMessages($personId, $cursor, self::PAGE);
            $messages = $later instanceof Refusal ? $this->refusals->forPerson($later, 'listPersonMessages') : $later;
        }

        return new Response($this->views->make('admin.people.messages', [
            'person' => $person,
            'currentPerson' => $this->access,
            'maySuspend' => $this->access->holds(PermissionKey::MembersPersonSuspend),
            'mayReset' => $this->access->holds(PermissionKey::MembersSecondFactorReset),
            'signInsRevocable' => PersonSignIns::revocableBy($this->access, $person->id),
            'mayMerge' => $this->access->holds(PermissionKey::MembersPersonList) && ($this->access->holds(PermissionKey::MembersPersonMerge) || $this->access->holds(PermissionKey::MembersPersonMergeWithSignIn)),
            'mayLink' => $this->access->holds(PermissionKey::MessagesChatAccountTie),
            'messages' => $messages,
            'cursor' => $cursor,
        ])->render());
    }
}
