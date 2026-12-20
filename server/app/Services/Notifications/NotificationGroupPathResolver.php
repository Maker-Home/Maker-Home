<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\PathRecordResolver;
use App\Enums\Notifications\NotificationGroup;

/**
 * Resolves `notificationGroupKey` in a path (docs/design.md NTF-1, NTF-3): a group of notifications, by its
 * key. A key that names no group is not found. A group is the same for every caller and no record.
 */
final readonly class NotificationGroupPathResolver implements PathRecordResolver
{
    /**
     * The group a key names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?NotificationGroup
    {
        return NotificationGroup::tryFrom($value);
    }

    /**
     * None: its key is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}
