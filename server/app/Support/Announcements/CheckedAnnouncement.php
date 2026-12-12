<?php

declare(strict_types=1);

namespace App\Support\Announcements;

use App\Services\Announcements\AnnouncementRepository;
use Carbon\CarbonImmutable;

/**
 * An announcement checked before it is written (docs/design.md MSG-12): its start fixed, its end after it,
 * and each place it is posted to or kept in listed by its transport. Made only by
 * {@see AnnouncementRepository::check()}, which asks the transports over the network, so that
 * {@see AnnouncementRepository::write()} asks nothing outside the database and may run inside a caller's
 * transaction and its locks.
 */
final readonly class CheckedAnnouncement
{
    /**
     * @param  AnnouncementWriting  $writing  The announcement and its ticks.
     * @param  CarbonImmutable  $startsAt  Its start, in UTC: the one sent, or the moment it was checked.
     * @param  list<array{plugin_id: int, place: string, name: string}>  $persistentRows  The ticks of its persistent places, each with the name listed and its transport's row key.
     */
    public function __construct(
        public AnnouncementWriting $writing,
        public CarbonImmutable $startsAt,
        public array $persistentRows,
    ) {}
}
