<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationPage;
use App\Support\Notifications\NotificationTarget;

/**
 * Who a hook's notification tells where that can be many people, such as every member (docs/design.md
 * NTF-1): the notifications part's listener hands its recipients out a page at a time, each page a queued
 * job of its own, so no one job runs past the worker's time however many there are. Each page is read
 * again when its job runs, so it tells whoever is on it then, and a page run twice tells nobody twice,
 * since every message names the hook as its cause.
 */
interface PagedNotificationReceivers extends NotificationReceivers
{
    /**
     * The pages of one hook's notification, in order; none when what it named is gone.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  The hook.
     * @return list<NotificationPage>
     */
    public function getPages(NotificationEntry $entry, HookAnnouncement $hook): array;

    /**
     * The recipients on one page, as they stand now.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  The hook.
     * @param  NotificationPage  $page  The page.
     * @return list<NotificationTarget>
     */
    public function getTargetsOnPage(NotificationEntry $entry, HookAnnouncement $hook, NotificationPage $page): array;
}
