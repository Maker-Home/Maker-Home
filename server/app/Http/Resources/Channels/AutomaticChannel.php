<?php

declare(strict_types=1);

namespace App\Http\Resources\Channels;

use App\Support\Contract\Derived;
use App\Support\PublicId;

/**
 * An automatic channel (docs/design.md SLK-4, D96): the channel at its chat transport, the set of people
 * it follows, whether leaving the set removes a person, and how its last run went.
 */
final readonly class AutomaticChannel
{
    /**
     * @param  PublicId  $id  The automatic channel's id.
     * @param  PublicId  $pluginId  The chat transport's id.
     * @param  string  $place  The chat service's own id for the channel.
     * @param  string  $name  The channel's name, as the chat service gave it.
     * @param  bool  $private  Whether only its members see it, as the chat service gave it.
     * @param  AutomaticChannelPeopleSet  $peopleSet  The set of people it follows.
     * @param  bool  $removesPeople  Whether a person who leaves the set is removed from the channel: false for a set that only grows.
     * @param  ?\DateTimeInterface  $syncedAt  When its last run finished; null before the first. Derived.
     * @param  ?string  $problem  What stopped its last run, or held part of it over to the next, in a sentence an admin reads; null for nothing. Derived.
     * @param  \DateTimeInterface  $createdAt  When it was made automatic.
     */
    public function __construct(
        public PublicId $id,
        public PublicId $pluginId,
        public string $place,
        public string $name,
        public bool $private,
        public AutomaticChannelPeopleSet $peopleSet,
        public bool $removesPeople,
        #[Derived] public ?\DateTimeInterface $syncedAt,
        #[Derived] public ?string $problem,
        public \DateTimeInterface $createdAt,
    ) {}
}
