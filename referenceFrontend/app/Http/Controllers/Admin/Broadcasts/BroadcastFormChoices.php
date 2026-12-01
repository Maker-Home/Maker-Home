<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Broadcasts;

use App\ApiClient\ApiPool;
use App\ApiClient\Capability;
use App\ApiClient\CurrentToken;
use App\ApiClient\MailingListView;
use App\ApiClient\MailingListViewList;
use App\ApiClient\Plugin;
use App\ApiClient\PluginList;
use App\Services\Admin\CurrentPerson;

/**
 * What a broadcast's fields choose from (docs/design.md MSG-4, MSG-5), read for New broadcast and for a draft's
 * page: the mailing lists in use that `listMailingLists` answers, each with its recipients, read only for a
 * person whose role views them, its powers live now, since the API's list is open to anyone; and the message
 * transports by name, read only for a person who may list plugins. Where either is not read, or cannot be,
 * it is null: the lists' field is then drawn disabled and says so, and a chat service is typed by its id.
 */
final readonly class BroadcastFormChoices
{
    /** The most mailing lists and message transports offered: more than any installation has. */
    private const int MOST = 200;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  Whether the mailing lists and the chat services can be listed.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $access,
    ) {}

    /**
     * The choices, as the fields draw them.
     *
     * @return array{lists: ?list<MailingListView>, transports: ?list<Plugin>}
     */
    public function read(): array
    {
        $token = $this->access->token();
        $readsLists = $this->access->mayCall('readMailingList') && $token instanceof CurrentToken && $token->rolePowersLive;
        $askedLists = $readsLists ? $this->pool->listMailingLists(limit: self::MOST) : null;
        $askedTransports = $this->access->mayCall('listPlugins')
            ? $this->pool->listPlugins(Capability::MessageTransportInterface, null, null, self::MOST)
            : null;
        $lists = $askedLists?->answer();
        $transports = $askedTransports?->answer();

        return [
            'lists' => $lists instanceof MailingListViewList ? array_values(array_filter($lists->items, static fn (MailingListView $list): bool => $list->retiredAt === null)) : null,
            'transports' => $transports instanceof PluginList ? $transports->items : null,
        ];
    }
}
