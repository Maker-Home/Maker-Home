<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Announcements;

use App\ApiClient\ClosureAnnouncementInputChannels;
use App\Support\Api\ShownRefusal;

/**
 * One message transport as the form of a new announcement draws it (docs/design.md MSG-12): its name, a
 * heading over its ticks; the channels it offers a tick for, email and text, each drawn under the first
 * transport that carries it now; for one that posts to shared places, the places it lists now, or the
 * server's refusal to list them, in which case it offers none; and, among those places, each it lists as
 * a persistent place, with the most characters the place holds.
 */
final readonly class AnnouncementTransport
{
    /**
     * @param  string  $name  The transport's name.
     * @param  list<ClosureAnnouncementInputChannels>  $channels  The channels it offers a tick for.
     * @param  ?list<AnnouncementPlace>  $places  The places it lists now; null where it posts to none.
     * @param  ?ShownRefusal  $placesRefused  Why its places could not be read; null where they were.
     * @param  list<array{place: AnnouncementPlace, most: int}>  $persistentPlaces  The places it lists as
     *                                                                              persistent, each with the
     *                                                                              most characters it holds.
     */
    public function __construct(
        public string $name,
        public array $channels,
        public ?array $places,
        public ?ShownRefusal $placesRefused,
        public array $persistentPlaces = [],
    ) {}
}
