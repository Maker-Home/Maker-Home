<?php

declare(strict_types=1);

namespace App\Http\Resources\Messages;

use App\Support\Contract\Example;
use App\Support\Notifications\TransportDestination as DestinationValue;
use App\Support\PublicId;

/**
 * A destination a notification is posted to, as the API gives it (docs/design.md SLK-5).
 */
#[Example(['pluginId' => 'Tb4WpY8sHdKq7mZx2NvR9t', 'destination' => 'placeholderChannel'])]
final readonly class TransportDestination
{
    /**
     * @param  PublicId  $pluginId  The message transport that reaches the destination.
     * @param  string  $destination  The transport's own name or id for the destination.
     */
    public function __construct(
        public PublicId $pluginId,
        public string $destination,
    ) {}

    /**
     * The answer for a destination.
     *
     * @param  DestinationValue  $destination  The destination.
     */
    public static function of(DestinationValue $destination): self
    {
        return new self($destination->pluginId, $destination->destination);
    }
}
