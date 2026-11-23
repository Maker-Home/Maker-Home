<?php

declare(strict_types=1);

namespace App\Http\Resources\Messages;

use App\Enums\Broadcasts\BroadcastChannel;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A message transport a broadcast or an announcement can go by, as a holder of the permission to write a broadcast
 * reads it (docs/design.md MSG-4, MSG-12, INT-13): its id, the path's `pluginId` of `listSharedPlaces`,
 * its name, and the channels it carries now. Email and text go by one transport at a time, the one the
 * settings name or else the first, so only that one carries them now; a transport carries posts where it
 * posts to shared places, whose places `listSharedPlaces` lists. Nothing of its settings.
 */
#[Example(['pluginId' => 'Tb4WpY8sHdKq7mZx2NvR9t', 'name' => 'Placeholder chat', 'channels' => ['chatChannel']])]
final readonly class MessageTransport
{
    /**
     * @param  PublicId  $pluginId  The message transport's id.
     * @param  string  $name  The name in its manifest.
     * @param  list<BroadcastChannel>  $channels  The channels it carries now, in the catalogue's order.
     */
    public function __construct(
        public PublicId $pluginId,
        public string $name,
        #[Derived] public array $channels,
    ) {}
}
