<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Channels;

use App\Http\Requests\Channels\CreateAutomaticChannelRequest;
use App\Http\Resources\Channels\AutomaticChannel;
use App\Services\Channels\AutomaticChannels;
use App\Services\Channels\ChannelAnswers;
use App\Support\Refusal;

/**
 * Make a channel automatic (docs/design.md SLK-4, D96, D288): an admin presses Add on the form that adds
 * an automatic channel. It names a channel the chat plugin lists, which the plugin's own app then joins,
 * or a name for a channel the plugin makes, private or not, and the set of people the channel follows.
 * Within ten minutes the people who qualify are added and the people in it who no longer qualify are
 * removed and told, so it asks a recent reauthentication. A channel is automatic once. A repeat under the
 * same idempotency key answers the first.
 */
final readonly class CreateAutomaticChannel
{
    /**
     * @param  AutomaticChannels  $channels  The channels.
     * @param  ChannelAnswers  $answers  The answer.
     */
    public function __construct(
        private AutomaticChannels $channels,
        private ChannelAnswers $answers,
    ) {}

    /**
     * Make it.
     *
     * @param  CreateAutomaticChannelRequest  $request  The channel.
     * @return AutomaticChannel|Refusal A refusal with code `unknownReference` for a plugin, a set or a plan or
     *                                  role not on record; `chatTransportWindingDown` for a plugin not in
     *                                  use; `noWorkingChannel` for a plugin that does not keep channels'
     *                                  members, or a channel it does not keep or may not join, or a name
     *                                  it may not make; `channelAlreadyAutomatic`; `channelNameTaken`;
     *                                  `unavailable` when the chat service cannot be asked now.
     */
    public function __invoke(CreateAutomaticChannelRequest $request): AutomaticChannel|Refusal
    {
        $channel = $this->channels->create($request->writing());

        return $channel instanceof Refusal ? $channel : $this->answers->one($channel);
    }
}
