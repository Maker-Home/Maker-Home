<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\DirectorySyncs;

use App\Http\Requests\DirectorySyncs\ListChatChannelsRequest;
use App\Http\Resources\DirectorySyncs\ChatChannel;
use App\Services\DirectorySyncs\ChatChannelListing;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the channels the chat plugins can add and remove people in (docs/design.md SLK-4, D288): the form
 * that makes a channel a directory sync reads it to offer the channels that exist. Each chat plugin in use that
 * keeps channels' members, by name, and its channels in the chat service's own order, each with whether
 * it is synced already. The chat service's general channel, archived channels and channels shared with
 * another organization are not listed. A page may hold fewer channels than asked, and still have a next.
 */
final readonly class ListChatChannels
{
    /**
     * @param  ChatChannelListing  $listing  The channels.
     */
    public function __construct(private ChatChannelListing $listing) {}

    /**
     * One page of them.
     *
     * @param  ListChatChannelsRequest  $request  The filter and the page.
     * @return Page<ChatChannel>|Refusal A refusal with code `unknownReference` for a plugin that is not a
     *                                   chat plugin in use that keeps channels; `invalidArgument` for a cursor
     *                                   this list did not give; `unavailable` when a chat service cannot
     *                                   be asked now.
     */
    public function __invoke(ListChatChannelsRequest $request): Page|Refusal
    {
        return $this->listing->page($request->page(), $request->pluginId());
    }
}
