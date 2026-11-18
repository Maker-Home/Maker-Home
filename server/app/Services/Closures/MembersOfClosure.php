<?php

declare(strict_types=1);

namespace App\Services\Closures;

use App\Contracts\Notifications\NotificationReceivers;
use App\Enums\Catalogue\HookName;
use App\Models\Closures\Closure;
use App\Services\Notifications\NoticeValues;
use App\Services\PeopleSets\MembersInGoodStandingOrGrace;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;

/**
 * Who is told of a closure declared or lifted (docs/design.md EVT-27, NTF-3): every member in good standing
 * or in grace now, each with the closure's period and the announcement of the hook, the board's for one
 * declared and the reopening one for one lifted. It runs in the worker of the notifications part's
 * listener, after the hook, so the closure is read as it stands then; a closure not on record, or one
 * announced as lifted that is not, tells nobody. Anyone else, a person registered for a canceled class
 * who is not a member among them, is not told by it.
 */
final readonly class MembersOfClosure implements NotificationReceivers
{
    /**
     * @param  MembersInGoodStandingOrGrace  $members  Everyone who is a member now.
     * @param  ClosureNotices  $notices  The period's words.
     * @param  NoticeValues  $values  The values every notice to a person is filled with.
     */
    public function __construct(
        private MembersInGoodStandingOrGrace $members,
        private ClosureNotices $notices,
        private NoticeValues $values,
    ) {}

    /**
     * Every member now.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  `closure.declared` or `closure.lifted`.
     *
     * @throws \LogicException When the hook names no closure.
     */
    #[\Override]
    public function targets(NotificationEntry $entry, HookAnnouncement $hook): array
    {
        $closure = ClosurePlaces::closureOf($entry, $hook);
        $announcement = self::announcementOf($closure, $hook);
        if ($closure === null || $announcement === null) {
            return [];
        }
        $values = [...$this->notices->period($closure), ClosureNotices::ANNOUNCEMENT => $announcement];
        $targets = [];
        foreach ($this->members->people(null) as $person) {
            $targets[] = new NotificationTarget(Recipient::person($person), [...$this->values->of($person, $hook), ...$values]);
        }

        return $targets;
    }

    /**
     * The announcement a hook of a closure carries to people: the board's for one declared, the reopening
     * one for one lifted; null where there is none to carry.
     *
     * @param  ?Closure  $closure  The closure; null for one not on record.
     * @param  HookAnnouncement  $hook  The hook.
     */
    public static function announcementOf(?Closure $closure, HookAnnouncement $hook): ?string
    {
        return match (true) {
            $closure === null => null,
            $hook->name === HookName::ClosureLifted => $closure->reopening_announcement,
            default => $closure->announcement,
        };
    }
}
