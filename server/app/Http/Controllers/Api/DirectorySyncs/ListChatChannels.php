<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\DirectorySyncs;

use App\Http\Requests\DirectorySyncs\ListChatChannelsRequest;
use App\Http\Resources\DirectorySyncs\ChatChannelList;
use App\Services\DirectorySyncs\ChatChannelListing;
use App\Support\Refusal;

/**
 * List the channels the chat plugins can add and remove people in (SLK-4, SLK-1): each chat plugin in
 * use that keeps channels' members, by name, and its channels in the chat service's own order, each with whether
 * it is synced already. The chat service's general channel, archived channels and channels shared with
 * another organization are not listed. Every page names the chat plugins that could not be asked now, whose
 * channels are left out; where none could be, the list is refused.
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
     * @return ChatChannelList|Refusal A refusal with code `unknownReference` for a plugin that is not a
     *                                 chat plugin in use that keeps channels; `invalidArgument` for a cursor
     *                                 this list did not give; `unavailable` when no chat service listed
     *                                 can be asked now.
     */
    public function __invoke(ListChatChannelsRequest $request): ChatChannelList|Refusal
    {
        return $this->listing->page($request->page(), $request->pluginId());
    }
}
