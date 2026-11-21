<?php

declare(strict_types=1);

namespace App\Http\Resources\Blasts;

use App\Enums\Blasts\SharedPlaceState;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A shared place a blast posts to, as the API gives it (docs/design.md MSG-4, MSG-8, MSG-12): the transport
 * that reaches it, the transport's own name for it, and where its post stands, worked out from the message
 * the send recorded for it.
 */
#[Example(['pluginId' => 'Tb4WpY8sHdKq7mZx2NvR9t', 'place' => 'placeholderChannel', 'state' => 'sent'])]
final readonly class BlastSharedPlace
{
    /**
     * @param  PublicId  $pluginId  The message transport that reaches the place.
     * @param  string  $place  The transport's own name or id for the place.
     * @param  SharedPlaceState  $state  Where its post stands. Derived.
     */
    public function __construct(
        public PublicId $pluginId,
        public string $place,
        #[Derived] public SharedPlaceState $state,
    ) {}
}
