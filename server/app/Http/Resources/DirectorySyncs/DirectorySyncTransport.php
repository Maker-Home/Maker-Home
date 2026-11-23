<?php

declare(strict_types=1);

namespace App\Http\Resources\DirectorySyncs;

use App\Support\PublicId;

/**
 * A chat transport a directory sync can be made at (docs/design.md SLK-4): a chat plugin that is enabled and
 * adds and removes people in its channels. Its id is the `pluginId` that making a directory sync and the
 * list of chat channels take, and its name is the one a screen names the chat service by.
 */
final readonly class DirectorySyncTransport
{
    /**
     * @param  PublicId  $pluginId  The chat transport's id.
     * @param  string  $name  The name in its manifest.
     */
    public function __construct(
        public PublicId $pluginId,
        public string $name,
    ) {}
}
