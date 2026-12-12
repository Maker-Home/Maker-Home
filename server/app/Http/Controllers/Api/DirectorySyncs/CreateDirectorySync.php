<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\DirectorySyncs;

use App\Http\Requests\DirectorySyncs\CreateDirectorySyncRequest;
use App\Http\Resources\DirectorySyncs\DirectorySync;
use App\Services\DirectorySyncs\DirectorySyncResources;
use App\Services\DirectorySyncs\DirectorySyncs;
use App\Support\Refusal;

/**
 * Make a channel a directory sync (docs/design.md SLK-4, D96, D288): an admin presses Add on the form that adds
 * a directory sync. It names a channel the chat plugin lists, which the plugin's own app then joins,
 * or a name for a channel the plugin makes, private or not, and the set of people the channel follows.
 * Within ten minutes the people who qualify are added and the people in it who no longer qualify are
 * removed and told, so it asks a recent reauthentication. A channel is synced once. A repeat under the
 * same idempotency key answers the first.
 */
final readonly class CreateDirectorySync
{
    /**
     * @param  DirectorySyncs  $channels  The channels.
     * @param  DirectorySyncResources  $resources  The answer.
     */
    public function __construct(
        private DirectorySyncs $channels,
        private DirectorySyncResources $resources,
    ) {}

    /**
     * Make it.
     *
     * @param  CreateDirectorySyncRequest  $request  The channel.
     * @return DirectorySync|Refusal A refusal with code `unknownReference` for a plugin, a set or a plan or
     *                               role not on record; `chatTransportOff` for a plugin not in
     *                               use; `channelNotSyncable` for a plugin that does not keep channels'
     *                               members, or a channel it does not list or may not join;
     *                               `channelAlreadySynced`; `channelNameTaken` for a name a channel
     *                               there has or one it would not make a channel with; `unavailable`
     *                               when the chat service cannot be asked now.
     */
    public function __invoke(CreateDirectorySyncRequest $request): DirectorySync|Refusal
    {
        $channel = $this->channels->create($request->writing());

        return $channel instanceof Refusal ? $channel : $this->resources->one($channel);
    }
}
