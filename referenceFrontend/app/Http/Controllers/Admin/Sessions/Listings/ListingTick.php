<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions\Listings;

use App\ApiClient\SessionPublisherDefaults;

/**
 * One place on the session's form's "Post to": its id and name, its defaults by type of session as the API
 * answered them, and whether its tick is drawn ticked for each type of session the form draws ticks for
 * (EVT-38).
 */
final readonly class ListingTick
{
    /**
     * @param  string  $id  The place's id, as listSessionPublishers and the session's listings name it.
     * @param  string  $name  The place's name.
     * @param  ?SessionPublisherDefaults  $defaults  Its defaults by type; null where the server listed it on the session and not among the places.
     * @param  array<string, bool>  $posted  Whether the tick is drawn ticked, by the type of session, class or event.
     */
    public function __construct(
        public string $id,
        public string $name,
        public ?SessionPublisherDefaults $defaults,
        public array $posted,
    ) {}
}
