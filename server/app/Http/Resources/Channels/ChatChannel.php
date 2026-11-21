<?php

declare(strict_types=1);

namespace App\Http\Resources\Channels;

use App\Support\Contract\Derived;
use App\Support\PublicId;

/**
 * A channel at a chat transport that its members can be kept in (docs/design.md SLK-4, D288), as the
 * chat service gives it now, and whether it is automatic here already.
 */
final readonly class ChatChannel
{
    /**
     * @param  PublicId  $pluginId  The chat transport's id.
     * @param  string  $place  The chat service's own id for the channel, which making it automatic names.
     * @param  string  $name  The channel's name there.
     * @param  bool  $private  Whether only its members see it.
     * @param  ?PublicId  $automaticChannelId  The automatic channel it is here; null for none. Derived.
     */
    public function __construct(
        public PublicId $pluginId,
        public string $place,
        public string $name,
        public bool $private,
        #[Derived] public ?PublicId $automaticChannelId,
    ) {}
}
