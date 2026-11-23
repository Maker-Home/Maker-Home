<?php

declare(strict_types=1);

namespace App\Http\Resources\DirectorySyncs;

use App\Support\Contract\Derived;
use App\Support\PublicId;

/**
 * A channel at a chat transport that its members can be kept in (docs/design.md SLK-4, D288), as the
 * chat service gives it now, and whether it is synced here already.
 */
final readonly class ChatChannel
{
    /**
     * @param  PublicId  $pluginId  The chat transport's id.
     * @param  string  $pluginName  The chat service's name, as its plugin gives it, so a client names the service without another call.
     * @param  string  $place  The chat service's own id for the channel, which making it a directory sync names.
     * @param  string  $name  The channel's name there.
     * @param  bool  $private  Whether only its members see it.
     * @param  ?PublicId  $directorySyncId  The directory sync it is here; null for none. Derived.
     */
    public function __construct(
        public PublicId $pluginId,
        public string $pluginName,
        public string $place,
        public string $name,
        public bool $private,
        #[Derived] public ?PublicId $directorySyncId,
    ) {}
}
