<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events\Listings;

use App\ApiClient\EventPublisherDefaults;

/**
 * One place on the event's form's "Post to" (docs/design.md EVT-38): its id and name, its defaults by type
 * of event as listEventPublishers answered them, and whether its tick is drawn ticked for each type of
 * event the form draws ticks for.
 */
final readonly class ListingTick
{
    /**
     * @param  string  $id  The place's id, as listEventPublishers and the event's listings name it.
     * @param  string  $name  The place's name.
     * @param  ?EventPublisherDefaults  $defaults  Its defaults by type; null where the server listed it on the event and no longer among the places.
     * @param  array<string, bool>  $posted  Whether the tick is drawn ticked, by the type of event ({@see ListingChoices::CLASS_TYPE}, {@see ListingChoices::GENERAL_TYPE}).
     */
    public function __construct(
        public string $id,
        public string $name,
        public ?EventPublisherDefaults $defaults,
        public array $posted,
    ) {}
}
