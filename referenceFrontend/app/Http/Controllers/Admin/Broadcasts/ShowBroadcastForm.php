<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Broadcasts;

use App\ApiClient\ApiClient;
use App\ApiClient\Capability;
use App\ApiClient\CurrentToken;
use App\ApiClient\MailingListView;
use App\ApiClient\MailingListViewList;
use App\ApiClient\PermissionKey;
use App\ApiClient\PluginList;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/broadcasts/new` and `GET /admin/broadcasts/{broadcastId}/edit`: the form that makes a broadcast or changes
 * one (docs/design.md MSG-4, MSG-5): its name; the channels it goes by; the subject and body an email
 * carries and the text version a text and a chat channel carry; the mailing lists it goes to, each list in
 * use that `listMailingLists` answers, with its recipients, one still kept by the import drawn disabled; and
 * for a chat channel, the rows of chat service and channel the notification page draws, a service chosen
 * by name where the person may list plugins and typed by its id otherwise. The lists are read only for a
 * person whose role views them, its powers live now, since the API's list is open to anyone. Where the lists are not read, or cannot be, the field is drawn disabled and says so, and a change then leaves the lists as they are. A new one
 * carries the idempotency key its save sends. The list and the broadcast's page open it in a modal, and it is a
 * page of its own with script off.
 */
final readonly class ShowBroadcastForm
{
    /** The most mailing lists and message transports offered: more than any installation has. */
    private const int MOST = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  Whether the mailing lists and the chat services can be listed.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  IdempotencyKeys  $keys  A new one's idempotency key.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private IdempotencyKeys $keys,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  ?string  $broadcastId  The broadcast changed, from the path; null for a new one.
     */
    public function __invoke(Request $request, ?string $broadcastId = null): Response
    {
        $broadcast = null;
        if ($broadcastId !== null) {
            $broadcast = $this->api->readBroadcast($broadcastId);
            if ($broadcast instanceof Refusal) {
                return $this->pages->refusedPage($broadcast, 'readBroadcast', 'Edit the broadcast');
            }
        }
        $token = $this->access->token();
        $readsLists = $this->access->holds(PermissionKey::MessagesMailingListView) && $token instanceof CurrentToken && $token->rolePowersLive;
        $lists = $readsLists ? $this->api->listMailingLists(limit: self::MOST) : null;
        $transports = $this->access->holds(PermissionKey::SystemPluginView)
            ? $this->api->listPlugins(Capability::MessageTransportInterface, null, null, self::MOST)
            : null;

        return new Response($this->views->make('admin.broadcasts.form', [
            'broadcast' => $broadcast,
            'lists' => $lists instanceof MailingListViewList ? array_values(array_filter($lists->items, static fn (MailingListView $list): bool => $list->retiredAt === null)) : null,
            'transports' => $transports instanceof PluginList ? $transports->items : null,
            'idempotencyKey' => $broadcast === null ? $this->keys->forForm($request, SaveBroadcast::FORM) : null,
        ])->render());
    }
}
