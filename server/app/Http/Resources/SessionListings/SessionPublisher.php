<?php

declare(strict_types=1);

namespace App\Http\Resources\SessionListings;

use App\Enums\Sessions\ProgramType;
use App\Support\Contract\Example;
use App\Support\PublicId;
use App\Support\SessionListings\SessionListingDestination;

/**
 * A destination a session can be posted to, as the API gives it (EVT-13, EVT-38): its plugin's id
 * and name, and whether it posts each type of program by default.
 */
#[Example(['id' => 'Bs5kD8tL', 'name' => 'Sample events board'])]
final readonly class SessionPublisher
{
    /**
     * @param  PublicId  $id  The destination's id, its plugin's.
     * @param  string  $name  The destination's name, its plugin's.
     * @param  SessionPublisherDefaults  $defaults  Whether it posts each type of program where whoever manages the session chose nothing for it.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public SessionPublisherDefaults $defaults,
    ) {}

    /**
     * The answer for a destination.
     *
     * @param  SessionListingDestination  $destination  The destination.
     * @param  array<value-of<ProgramType>, bool>  $defaults  Whether it posts each type by default, by the type's value.
     */
    public static function of(SessionListingDestination $destination, array $defaults): self
    {
        return new self($destination->id(), $destination->name(), SessionPublisherDefaults::of($defaults));
    }
}
