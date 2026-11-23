<?php

declare(strict_types=1);

namespace App\Http\Resources\DirectorySyncs;

use App\Support\Contract\Derived;
use App\Support\PublicId;

/**
 * A directory sync (docs/design.md SLK-4, D96): the channel at its chat transport, the set of people
 * it follows, whether leaving the set removes a person, and how its last run went.
 */
final readonly class DirectorySync
{
    /**
     * @param  PublicId  $id  The directory sync's id.
     * @param  PublicId  $pluginId  The chat transport's id.
     * @param  string  $pluginName  The chat service's name, as its plugin gives it, so a client names the service without another call.
     * @param  string  $place  The chat service's own id for the channel.
     * @param  string  $channelName  The channel's name, as the chat service gave it.
     * @param  bool  $channelPrivate  Whether only its members see it, as the chat service gave it.
     * @param  DirectorySyncPeopleSet  $peopleSet  The set of people it follows.
     * @param  bool  $removesPeople  Whether a person who leaves the set is removed from the channel: false for a set that only grows.
     * @param  ?\DateTimeInterface  $syncedAt  When its last run finished; null before the first. Derived.
     * @param  ?string  $problem  What stopped its last run, or held part of it over to the next, in a sentence an admin reads; null for nothing. Derived.
     * @param  \DateTimeInterface  $createdAt  When it was made a directory sync.
     */
    public function __construct(
        public PublicId $id,
        public PublicId $pluginId,
        public string $pluginName,
        public string $place,
        public string $channelName,
        public bool $channelPrivate,
        public DirectorySyncPeopleSet $peopleSet,
        public bool $removesPeople,
        #[Derived] public ?\DateTimeInterface $syncedAt,
        #[Derived] public ?string $problem,
        public \DateTimeInterface $createdAt,
    ) {}
}
