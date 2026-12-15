<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions\Listings;

use App\ApiClient\SessionPublisherDefaults;

/**
 * One place on the session's form's "Post to" (docs/design.md EVT-38): its id and name, its defaults by type
 * of session as listSessionPublishers answered them, and whether its tick is drawn ticked for each type of
 * session the form draws ticks for.
 */
final readonly class ListingTick
{
    /**
     * @param  string  $id  The place's id, as listSessionPublishers and the session's listings name it.
     * @param  string  $name  The place's name.
     * @param  ?SessionPublisherDefaults  $defaults  Its defaults by type; null where the server listed it on the session and no longer among the places.
     * @param  array<string, bool>  $posted  Whether the tick is drawn ticked, by the type of session ({@see ListingChoices::CLASS_TYPE}, {@see ListingChoices::EVENT_TYPE}).
     */
    public function __construct(
        public string $id,
        public string $name,
        public ?SessionPublisherDefaults $defaults,
        public array $posted,
    ) {}
}
