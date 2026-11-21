<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Announcements;

use App\ApiClient\PostAnnouncementRequestChannels;
use App\Support\Api\ShownRefusal;

/**
 * One message transport as the form of a new announcement draws it (docs/design.md MSG-12): its name, a
 * heading over its ticks; the channels it offers a tick for, email and text, each drawn under the first
 * transport that carries it now; and, for one that posts to shared places, the places it lists now, or
 * the server's refusal to list them, in which case it offers none.
 */
final readonly class AnnouncementTransport
{
    /**
     * @param  string  $name  The transport's name.
     * @param  list<PostAnnouncementRequestChannels>  $channels  The channels it offers a tick for.
     * @param  ?list<AnnouncementPlace>  $places  The places it lists now; null where it posts to none.
     * @param  ?ShownRefusal  $placesRefused  Why its places could not be read; null where they were.
     */
    public function __construct(
        public string $name,
        public array $channels,
        public ?array $places,
        public ?ShownRefusal $placesRefused,
    ) {}
}
