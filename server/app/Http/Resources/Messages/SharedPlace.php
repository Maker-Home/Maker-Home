<?php

declare(strict_types=1);

namespace App\Http\Resources\Messages;

use App\Support\Contract\Example;
use App\Support\Notifications\SharedPlace as Place;
use App\Support\PublicId;

/**
 * A shared place a notification is posted to, as the API gives it (docs/design.md SLK-5).
 */
#[Example(['providerId' => 'Tb4WpY8sHdKq7mZx2NvR9t', 'place' => 'placeholderChannel'])]
final readonly class SharedPlace
{
    /**
     * @param  PublicId  $providerId  The message transport that reaches the place.
     * @param  string  $place  The transport's own name or id for the place.
     */
    public function __construct(
        public PublicId $providerId,
        public string $place,
    ) {}

    /**
     * The answer for a place.
     *
     * @param  Place  $place  The place.
     */
    public static function of(Place $place): self
    {
        return new self($place->providerId, $place->place);
    }
}
