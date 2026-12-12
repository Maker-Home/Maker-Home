<?php

declare(strict_types=1);

namespace App\Services\Announcements;

use App\Contracts\PathRecordResolver;
use App\Models\Announcements\Announcement;

/**
 * Resolves `announcementId` in a path (docs/design.md SEC-10, MSG-12): an announcement by its public id.
 * Whether the caller may read or change it is asked next: of the permission function for a change, and of
 * the read itself, which answers one the caller may not read as not found.
 */
final readonly class AnnouncementPathResolver implements PathRecordResolver
{
    /**
     * @param  AnnouncementRepository  $announcements  The announcements.
     */
    public function __construct(private AnnouncementRepository $announcements) {}

    /**
     * The announcement an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?Announcement
    {
        return $this->announcements->find($value);
    }

    /**
     * None: its id is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}
