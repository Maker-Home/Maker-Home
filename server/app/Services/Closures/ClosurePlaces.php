<?php

declare(strict_types=1);

namespace App\Services\Closures;

use App\Contracts\Notifications\NotificationReceivers;
use App\Models\Closures\Closure;
use App\Services\Notifications\NoticeValues;
use App\Services\Notifications\NotificationWordings;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\SharedPlace;

/**
 * Where a post of a closure declared or lifted goes (docs/design.md EVT-27, SLK-5, SLK-9): each shared place
 * an admin set for the notification, with the organization's name, the closure's period and the
 * announcement the hook carries. Nothing about a person is read. No place set posts nowhere. A closure
 * declared that is lifted since is posted nowhere.
 */
final readonly class ClosurePlaces implements NotificationReceivers
{
    /**
     * @param  NotificationWordings  $wordings  The places set for it.
     * @param  ClosureNotices  $notices  The period's words.
     * @param  NoticeValues  $values  The organization's name and the time.
     */
    public function __construct(
        private NotificationWordings $wordings,
        private ClosureNotices $notices,
        private NoticeValues $values,
    ) {}

    /**
     * Every shared place set for it.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  `closure.declared` or `closure.lifted`.
     *
     * @throws \LogicException When the hook names no closure.
     */
    #[\Override]
    public function targets(NotificationEntry $entry, HookAnnouncement $hook): array
    {
        $told = MembersOfClosure::told($entry, $hook);
        if ($told === null) {
            return [];
        }
        [$closure, $announcement] = $told;
        $values = [...$this->values->general($hook), ...$this->notices->period($closure), ClosureNotices::ANNOUNCEMENT => $announcement, ClosureStillDeclared::CLOSURE => $closure->public_id];

        return array_map(static fn (SharedPlace $place): NotificationTarget => new NotificationTarget(Recipient::place($place), $values), $this->wordings->sharedPlacesOf($entry));
    }

    /**
     * The closure a hook names; null for one not on record.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  The hook.
     *
     * @throws \LogicException When the hook names no closure.
     */
    public static function closureOf(NotificationEntry $entry, HookAnnouncement $hook): ?Closure
    {
        $closureId = $hook->ids['closureId'] ?? throw new \LogicException("The hook {$hook->name->value} names no closure, so the notification {$entry->key} has nothing to tell of.");

        return Closure::query()->where('public_id', $closureId)->first();
    }
}
