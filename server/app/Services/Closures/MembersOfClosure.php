<?php

declare(strict_types=1);

namespace App\Services\Closures;

use App\Contracts\Notifications\PagedNotificationReceivers;
use App\Enums\Catalogue\HookName;
use App\Models\Closures\Closure;
use App\Models\People\Person;
use App\Services\Notifications\NoticeValues;
use App\Services\PeopleSets\MembersInGoodStandingOrGrace;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationPage;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;

/**
 * Who is told of a closure declared or lifted (docs/design.md EVT-27, NTF-3): every member in good standing
 * or in grace, each with the closure's period, its reason and the announcement of the hook, the board's for
 * one declared and the reopening one for one lifted. It runs in the worker of the notifications part's
 * listener, after the hook, so the closure is read as it stands then; a closure not on record, or one
 * declared that is lifted since, tells nobody. Anyone else, a person registered for a canceled class who
 * is not a member among them, is not told by it.
 *
 * The members are handed out in pages of {@see self::PAGE}, in the order of their row keys, the members of
 * that moment each on one page; each page is read again when it is sent, so it tells whoever on it is a
 * member then.
 */
final readonly class MembersOfClosure implements PagedNotificationReceivers
{
    /** How many members a page takes. */
    public const int PAGE = 100;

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
     * Every member now, on every page.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  `closure.declared` or `closure.lifted`.
     *
     * @throws \LogicException When the hook names no closure.
     */
    #[\Override]
    public function targets(NotificationEntry $entry, HookAnnouncement $hook): array
    {
        $targets = [];
        foreach ($this->pages($entry, $hook) as $page) {
            array_push($targets, ...$this->targetsOn($entry, $hook, $page));
        }

        return $targets;
    }

    /**
     * The pages of the members now.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  `closure.declared` or `closure.lifted`.
     *
     * @throws \LogicException When the hook names no closure.
     */
    #[\Override]
    public function pages(NotificationEntry $entry, HookAnnouncement $hook): array
    {
        if (self::told($entry, $hook) === null) {
            return [];
        }

        return NotificationPage::of(array_map(static fn (Person $person): int => $person->id, $this->members->people(null)), self::PAGE);
    }

    /**
     * The members on one page now.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  `closure.declared` or `closure.lifted`.
     * @param  NotificationPage  $page  The page.
     *
     * @throws \LogicException When the hook names no closure.
     */
    #[\Override]
    public function targetsOn(NotificationEntry $entry, HookAnnouncement $hook, NotificationPage $page): array
    {
        $told = self::told($entry, $hook);
        if ($told === null) {
            return [];
        }
        [$closure, $announcement] = $told;
        $values = [
            ...$this->notices->period($closure),
            ClosureNotices::REASON => $closure->reason,
            ClosureNotices::ANNOUNCEMENT => $announcement,
            ClosureStillDeclared::CLOSURE => $closure->public_id,
        ];
        $targets = [];
        foreach ($this->members->peopleBetween($page->afterKey, $page->throughKey) as $person) {
            $targets[] = new NotificationTarget(Recipient::person($person), [...$this->values->of($person, $hook), ...$values]);
        }

        return $targets;
    }

    /**
     * The closure a hook names and the announcement it carries, where it is still to be told of: on record,
     * and, for one declared, not lifted since; null otherwise.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  The hook.
     * @return ?array{0: Closure, 1: string}
     *
     * @throws \LogicException When the hook names no closure.
     */
    public static function told(NotificationEntry $entry, HookAnnouncement $hook): ?array
    {
        $closure = ClosurePlaces::closureOf($entry, $hook);
        if ($closure === null) {
            return null;
        }
        $announcement = $hook->name === HookName::ClosureLifted ? $closure->reopening_announcement : ($closure->lifted_at === null ? $closure->announcement : null);

        return $announcement === null ? null : [$closure, $announcement];
    }
}
