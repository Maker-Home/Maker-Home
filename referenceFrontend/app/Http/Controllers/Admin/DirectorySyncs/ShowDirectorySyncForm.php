<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\DirectorySyncs;

use App\ApiClient\ApiClient;
use App\ApiClient\ChatChannel;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\MailingLists\MailingListChoices;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/directorySyncs/new`: the form that makes a channel a directory sync (docs/design.md SLK-4). It reads the
 * channels the chat plugins in use can keep (listChatChannels, every page) and offers those not synced
 * yet, or a new channel by its name, private or not, where every listed channel comes from one plugin; and
 * the sets of people with the records a set names ({@see MailingListChoices}). It carries the idempotency
 * key its save sends. A refused read of the channels is drawn with no form. The Channels page opens it in
 * a modal, and it is a page of its own with script off. A course's page opens it with its set of people
 * fixed to those who completed the course ({@see DirectorySyncInput::fixed()}).
 */
final readonly class ShowDirectorySyncForm
{
    /** The most pages of channels read before the form offers what it has. */
    private const int PAGES = 20;

    /**
     * @param  ApiClient  $api  The API.
     * @param  MailingListChoices  $choices  The sets of people and their records.
     * @param  RefusalsForPeople  $refusals  A refused read, as the form shows it.
     * @param  Factory  $views  Blade.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     */
    public function __construct(
        private ApiClient $api,
        private MailingListChoices $choices,
        private RefusalsForPeople $refusals,
        private Factory $views,
        private IdempotencyKeys $keys,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left, and the set fixed in its query.
     */
    public function __invoke(Request $request): Response
    {
        $channels = $this->chatChannels();
        if ($channels instanceof ShownRefusal) {
            return new Response($this->views->make('admin.directorySyncs.form', [
                'channelsRefusal' => $channels, 'channels' => [], 'pluginIds' => [], 'sets' => [], 'records' => [], 'fixed' => null, 'idempotencyKey' => '',
            ])->render());
        }
        $sets = $this->choices->sets();
        $records = $sets instanceof ShownRefusal ? [] : $this->choices->records($sets);

        return new Response($this->views->make('admin.directorySyncs.form', [
            'channelsRefusal' => null,
            'channels' => array_values(array_filter($channels, static fn (ChatChannel $channel): bool => $channel->directorySyncId === null)),
            'pluginIds' => array_values(array_unique(array_map(static fn (ChatChannel $channel): string => $channel->pluginId, $channels))),
            'sets' => $sets,
            'records' => $records,
            'fixed' => DirectorySyncInput::fixed($request, $sets, $records),
            'idempotencyKey' => $this->keys->forForm($request, AddDirectorySync::FORM),
        ])->render());
    }

    /**
     * Every channel the chat plugins in use list, page after page, or the refusal of a read.
     *
     * @return list<ChatChannel>|ShownRefusal
     */
    private function chatChannels(): array|ShownRefusal
    {
        $channels = [];
        $cursor = null;
        for ($read = 0; $read < self::PAGES; $read++) {
            $page = $this->api->listChatChannels(cursor: $cursor, limit: MailingListChoices::MOST);
            if ($page instanceof Refusal) {
                return $this->refusals->forPerson($page, 'listChatChannels');
            }
            array_push($channels, ...$page->items);
            $cursor = $page->nextCursor;
            if ($cursor === null) {
                break;
            }
        }

        return $channels;
    }
}
