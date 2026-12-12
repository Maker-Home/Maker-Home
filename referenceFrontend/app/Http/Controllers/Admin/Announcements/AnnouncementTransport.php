<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Announcements;

use App\ApiClient\AnnouncementChannel;
use App\Support\Api\ShownRefusal;

/**
 * One message transport as the form of a new announcement draws it (docs/design.md MSG-12): its name, a
 * heading over its ticks; the channels it offers a tick for, email and text, each drawn under the first
 * transport that carries it now; for one that posts to destinations, the destinations it lists now, or the
 * server's refusal to list them, in which case it offers none; and, among those destinations, each it lists as
 * a pinned destination, with the most characters the destination holds.
 */
final readonly class AnnouncementTransport
{
    /**
     * @param  string  $name  The transport's name.
     * @param  list<AnnouncementChannel>  $channels  The channels it offers a tick for.
     * @param  ?list<AnnouncementDestination>  $destinations  The destinations it lists now; null where it posts to none.
     * @param  ?ShownRefusal  $destinationsRefused  Why its destinations could not be read; null where they were.
     * @param  list<array{destination: AnnouncementDestination, most: int}>  $pinnedDestinations  The destinations it lists as
     *                                                                                            persistent, each with the
     *                                                                                            most characters it holds.
     */
    public function __construct(
        public string $name,
        public array $channels,
        public ?array $destinations,
        public ?ShownRefusal $destinationsRefused,
        public array $pinnedDestinations = [],
    ) {}
}
