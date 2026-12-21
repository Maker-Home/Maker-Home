<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\NotificationStatus;
use App\Enums\Notifications\WordingVersion;

/**
 * Which notifications the catalogue's list keeps (docs/design.md NTF-1, ADM-1): each filter optional, every
 * one given kept to together. A word is found in the notification's key or in its long version's default
 * subject, case ignored, and every word must be found.
 */
final readonly class NotificationFilter
{
    /**
     * @param  ?NotificationGroup  $group  Only the notifications of this group; null for all.
     * @param  list<NotificationStatus>  $statuses  Only those that stand one of these ways; none for every one.
     * @param  list<string>  $words  Words each found in the key or the long version's default subject; none for any.
     */
    public function __construct(
        public ?NotificationGroup $group = null,
        public array $statuses = [],
        public array $words = [],
    ) {}

    /**
     * Whether a notification is of the group and has every word, which the catalogue alone answers.
     *
     * @param  NotificationEntry  $entry  The notification.
     */
    public function keeps(NotificationEntry $entry): bool
    {
        if ($this->group !== null && $entry->group !== $this->group) {
            return false;
        }
        $searched = mb_strtolower($entry->key.' '.($entry->carries(WordingVersion::Long) ? (string) $entry->defaultWording(WordingVersion::Long)->subject : ''));
        foreach ($this->words as $word) {
            if (! str_contains($searched, mb_strtolower($word))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a notification that stands so is kept by the statuses asked for.
     *
     * @param  NotificationStatus  $status  How it stands.
     */
    public function keepsStatus(NotificationStatus $status): bool
    {
        return $this->statuses === [] || in_array($status, $this->statuses, true);
    }

    /**
     * What a cursor of the list so filtered is bound to: the list's name with each filter given, so a cursor
     * given for one set of filters is refused under another.
     */
    public function boundTo(): string
    {
        $bound = $this->group === null ? 'notifications' : 'notifications:'.$this->group->value;
        if ($this->statuses !== []) {
            $bound .= '|status='.implode(',', array_map(static fn (NotificationStatus $status): string => $status->value, $this->statuses));
        }
        if ($this->words !== []) {
            $bound .= '|search='.mb_strtolower(implode(' ', $this->words));
        }

        return $bound;
    }
}
