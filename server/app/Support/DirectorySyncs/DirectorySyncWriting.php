<?php

declare(strict_types=1);

namespace App\Support\DirectorySyncs;

use App\Support\PeopleSets\PeopleSetChoice;

/**
 * A directory sync asked for (docs/design.md SLK-4, D288): the chat transport, the set of people it
 * follows, and either a channel that exists there, by its id, or the name of one to make, private or not.
 */
final readonly class DirectorySyncWriting
{
    /**
     * @param  string  $pluginId  The chat transport's public id.
     * @param  PeopleSetChoice  $peopleSet  The set of people it follows.
     * @param  ?string  $channelId  The id at the transport of a channel that exists; null for one to make.
     * @param  ?string  $channelName  The name of a channel to make; null for one that exists.
     * @param  bool  $channelPrivate  Whether a channel made is private.
     *
     * @throws \InvalidArgumentException When neither or both of a channel and a name are given.
     */
    public function __construct(
        public string $pluginId,
        public PeopleSetChoice $peopleSet,
        public ?string $channelId,
        public ?string $channelName,
        public bool $channelPrivate,
    ) {
        if (($channelId === null) === ($channelName === null)) {
            throw new \InvalidArgumentException('A directory sync names a channel that exists or a name to make one, one and not both.');
        }
    }
}
