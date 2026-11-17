<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Channels;

use App\Models\Channels\AutomaticChannel;
use App\Services\Channels\AutomaticChannels;

/**
 * Delete an automatic channel (docs/design.md SLK-4): an admin presses Delete on the Channels page. The
 * channel and the people in it stay at the chat service, and nobody is added or removed any more.
 */
final readonly class DeleteAutomaticChannel
{
    /**
     * @param  AutomaticChannels  $channels  The channels.
     */
    public function __construct(private AutomaticChannels $channels) {}

    /**
     * Delete it.
     *
     * @param  AutomaticChannel  $automaticChannelId  The channel the path named.
     */
    public function __invoke(AutomaticChannel $automaticChannelId): null
    {
        $this->channels->delete($automaticChannelId);

        return null;
    }
}
