<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\PathRecordResolver;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;

/**
 * Resolves `notificationKey` in a path (docs/design.md NTF-1): a notification of the catalogue, by its
 * key. A key nothing declares is not found.
 */
final readonly class NotificationPathResolver implements PathRecordResolver
{
    /**
     * @param  NotificationCatalogue  $catalogue  The notifications.
     */
    public function __construct(private NotificationCatalogue $catalogue) {}

    /**
     * The notification a key names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?NotificationEntry
    {
        return $this->catalogue->find($value);
    }
}
