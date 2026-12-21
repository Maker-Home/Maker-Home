<?php

declare(strict_types=1);

namespace App\Http\Resources\Messages;

use App\Support\PublicId;

/**
 * A message transport's section of its plugin's page that lists the destinations a post may go to
 * (docs/design.md INT-6, MSG-12, SLK-1): what the page needs to read them, by `listDestinations`, which
 * answers them to a caller who may view message transports. The section itself carries no destination.
 */
final readonly class DestinationsSection
{
    /**
     * @param  PublicId  $pluginId  The message transport's id, the path's `pluginId` of `listDestinations`.
     */
    public function __construct(
        public PublicId $pluginId,
    ) {}
}
