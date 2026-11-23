<?php

declare(strict_types=1);

namespace App\Http\Resources\Broadcasts;

use App\Enums\Broadcasts\SharedPlaceState;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A shared place a broadcast posts to, as the API gives it (docs/design.md MSG-4, MSG-8, MSG-12): the transport
 * that reaches it, the transport's own id for it, the name the transport listed for it when it was written
 * to the broadcast, and where its post stands, worked out from the message the send recorded for it.
 */
#[Example(['pluginId' => 'Tb4WpY8sHdKq7mZx2NvR9t', 'place' => 'C0PLACEHOLD', 'name' => 'placeholder-channel', 'state' => 'sent'])]
final readonly class BroadcastSharedPlace
{
    /**
     * @param  PublicId  $pluginId  The message transport that reaches the place.
     * @param  string  $place  The transport's own id for the place.
     * @param  ?string  $name  The name the transport listed for the place when it was written to the broadcast,
     *                         kept as it was then; null where the transport did not list it.
     * @param  SharedPlaceState  $state  Where its post stands. Derived.
     */
    public function __construct(
        public PublicId $pluginId,
        public string $place,
        public ?string $name,
        #[Derived] public SharedPlaceState $state,
    ) {}
}
