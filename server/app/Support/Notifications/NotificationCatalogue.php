<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Enums\Catalogue\HookName;

/**
 * The one catalogue of notifications (docs/design.md NTF-1): each part declares its own from its service
 * provider's `boot()`, and nowhere else.
 *
 *     $this->app->make(NotificationCatalogue::class)->declare(new NotificationEntry(...));
 *
 * One per process, bound as a singleton. Once every part has booted, the notifications part listens for
 * every hook that causes one, so a notification is sent because its hook was announced.
 */
final class NotificationCatalogue
{
    /** @var array<string, NotificationEntry> The entries, by key. */
    private array $entries = [];

    /**
     * Declare one notification.
     *
     * @param  NotificationEntry  $entry  The notification.
     *
     * @throws \LogicException When its key is declared already.
     */
    public function declare(NotificationEntry $entry): void
    {
        if (isset($this->entries[$entry->key])) {
            throw new \LogicException("The notification {$entry->key} is declared twice.");
        }
        $this->entries[$entry->key] = $entry;
    }

    /**
     * One notification, by key; null for a key nothing declared.
     *
     * @param  string  $key  The key.
     */
    public function find(string $key): ?NotificationEntry
    {
        return $this->entries[$key] ?? null;
    }

    /**
     * Every notification, in key order.
     *
     * @return list<NotificationEntry>
     */
    public function all(): array
    {
        $entries = $this->entries;
        ksort($entries, SORT_STRING);

        return array_values($entries);
    }

    /**
     * The notifications a hook causes, in key order.
     *
     * @param  HookName  $hook  The hook.
     * @return list<NotificationEntry>
     */
    public function ofHook(HookName $hook): array
    {
        return array_values(array_filter($this->all(), static fn (NotificationEntry $entry): bool => $entry->hook === $hook));
    }

    /**
     * Every hook that causes a notification.
     *
     * @return list<HookName>
     */
    public function hooks(): array
    {
        $hooks = [];
        foreach ($this->entries as $entry) {
            if ($entry->hook !== null && ! in_array($entry->hook, $hooks, true)) {
                $hooks[] = $entry->hook;
            }
        }

        return $hooks;
    }
}
