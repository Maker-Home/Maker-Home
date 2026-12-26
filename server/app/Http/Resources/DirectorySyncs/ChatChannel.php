<?php

declare(strict_types=1);

namespace App\Http\Resources\DirectorySyncs;

use App\Http\Resources\Reference;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * A channel at a chat transport that its members can be kept in (SLK-4, SLK-1), as the
 * chat service gives it now, and whether it is synced here already.
 */
#[Example(['channelId' => 'C0SAMPLE42', 'name' => 'members', 'private' => false, 'directorySyncId' => null])]
final readonly class ChatChannel
{
    /**
     * @param  Reference  $plugin  The chat transport's id.
     * @param  string  $channelId  The chat service's own id for the channel, which making it a directory sync names.
     * @param  string  $name  The channel's name there.
     * @param  bool  $private  Whether only its members see it.
     * @param  ?PublicId  $directorySyncId  The directory sync it is here; null for none. Derived.
     */
    public function __construct(
        #[References('plugin')] public Reference $plugin,
        public string $channelId,
        public string $name,
        public bool $private,
        #[Derived] public ?PublicId $directorySyncId,
    ) {}
}
