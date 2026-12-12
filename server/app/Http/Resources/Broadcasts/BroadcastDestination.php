<?php

declare(strict_types=1);

namespace App\Http\Resources\Broadcasts;

use App\Enums\Broadcasts\DestinationState;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A destination a broadcast posts to, as the API gives it (docs/design.md MSG-4, MSG-8, MSG-12): the transport
 * that reaches it, the transport's own id for it, the name the transport listed for it when it was written
 * to the broadcast, and where its post stands, worked out from the message the send recorded for it.
 */
#[Example(['pluginId' => 'Tb4WpY8sHdKq7mZx2NvR9t', 'destination' => 'C0PLACEHOLD', 'name' => 'placeholder-channel', 'state' => 'sent'])]
final readonly class BroadcastDestination
{
    /**
     * @param  PublicId  $pluginId  The message transport that reaches the destination.
     * @param  string  $destination  The transport's own id for the destination.
     * @param  ?string  $name  The name the transport listed for the destination when it was written to the broadcast,
     *                         kept as it was then; null where the transport did not list it.
     * @param  DestinationState  $state  Where its post stands. Derived.
     */
    public function __construct(
        public PublicId $pluginId,
        public string $destination,
        public ?string $name,
        #[Derived] public DestinationState $state,
    ) {}
}
