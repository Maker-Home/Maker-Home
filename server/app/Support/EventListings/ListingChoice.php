<?php

declare(strict_types=1);

namespace App\Support\EventListings;

/**
 * What whoever manages an event chose for one place it can be posted to (docs/design.md EVT-13, EVT-38):
 * the place by its id, and whether the event is posted there.
 */
final readonly class ListingChoice
{
    /**
     * @param  string  $publisherId  The place's id, its plugin's.
     * @param  bool  $posted  Whether the event is posted there.
     */
    public function __construct(
        public string $publisherId,
        public bool $posted,
    ) {}
}
