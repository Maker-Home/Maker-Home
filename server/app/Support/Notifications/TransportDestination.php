<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Support\PublicId;

/**
 * A destination a notification is posted to (docs/design.md SLK-5, MSG-1): the message transport that
 * reaches it, and the transport's own name for it. Nothing personal is ever posted to one (SLK-9).
 */
final readonly class TransportDestination
{
    /**
     * @param  PublicId  $pluginId  The message transport's id.
     * @param  string  $destination  The transport's own name or id for the destination.
     */
    public function __construct(
        public PublicId $pluginId,
        public string $destination,
    ) {}
}
