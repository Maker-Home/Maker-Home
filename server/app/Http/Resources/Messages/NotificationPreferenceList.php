<?php

declare(strict_types=1);

namespace App\Http\Resources\Messages;

/**
 * One page of what a person chose for each notification that tells people one by one, in the order of
 * the notifications' keys (docs/design.md NTF-3, API-5).
 */
final readonly class NotificationPreferenceList
{
    /**
     * @param  list<NotificationPreference>  $items  One for each notification, by its key.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
