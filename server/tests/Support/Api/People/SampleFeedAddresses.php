<?php

declare(strict_types=1);

namespace Tests\Support\Api\People;

use App\Http\Resources\CalendarFeeds\CalendarFeedAddress;

/**
 * An answer that carries secrets below its top: a list of secret addresses, for the route walk's own test.
 */
final readonly class SampleFeedAddresses
{
    /**
     * @param  string  $name  What the list is called.
     * @param  list<CalendarFeedAddress>  $addresses  The addresses, each a secret.
     */
    public function __construct(
        public string $name,
        public array $addresses,
    ) {}
}
