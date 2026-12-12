<?php

declare(strict_types=1);

namespace App\Support\Broadcasts;

use App\Enums\Broadcasts\BroadcastChannel;
use App\Support\Notifications\TransportDestination;

/**
 * A change of a broadcast's fields (docs/design.md MSG-4): only what was sent changes, and a version sent as
 * null is cleared.
 */
final readonly class BroadcastChange
{
    /**
     * @param  ?string  $name  The new name; null to leave it.
     * @param  bool  $changesLongVersion  Whether the long version was sent.
     * @param  ?BroadcastLongVersion  $longVersion  The long version sent; null to clear it.
     * @param  bool  $changesShortVersion  Whether the short version was sent.
     * @param  ?string  $shortBody  The short version sent; null to clear it.
     * @param  ?list<BroadcastChannel>  $channels  The channels, whole; null to leave them.
     * @param  ?list<string>  $listIds  The mailing lists' public ids, whole; null to leave them.
     * @param  ?list<TransportDestination>  $destinations  The destinations, whole; null to leave them.
     */
    public function __construct(
        public ?string $name = null,
        public bool $changesLongVersion = false,
        public ?BroadcastLongVersion $longVersion = null,
        public bool $changesShortVersion = false,
        public ?string $shortBody = null,
        public ?array $channels = null,
        public ?array $listIds = null,
        public ?array $destinations = null,
    ) {}
}
