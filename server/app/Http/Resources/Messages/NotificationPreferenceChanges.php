<?php

declare(strict_types=1);

namespace App\Http\Resources\Messages;

/**
 * What a person chose for each notification a batch changed, as the list of their choices now gives each,
 * in the order the batch named them (docs/design.md NTF-3, AIP-234).
 */
final readonly class NotificationPreferenceChanges
{
    /**
     * @param  list<NotificationPreference>  $notificationPreferences  One for each notification changed, as it now stands.
     */
    public function __construct(
        public array $notificationPreferences,
    ) {}
}
