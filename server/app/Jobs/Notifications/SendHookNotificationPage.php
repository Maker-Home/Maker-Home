<?php

declare(strict_types=1);

namespace App\Jobs\Notifications;

use App\Contracts\Notifications\Notifier;
use App\Contracts\Notifications\PagedNotificationReceivers;
use App\Jobs\JobQueue\QueuedJob;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationPage;
use Illuminate\Contracts\Container\Container;

/**
 * Sends one page of a hook's notification (docs/design.md NTF-1, INT-7): pushed by the notifications
 * part's listener for each page its receivers hand out ({@see PagedNotificationReceivers}), naming the
 * notification, the hook and the page, so no address or word is in the queue. The page is read when the
 * job runs, and each message names the hook as its cause, so a page run again, after it was cut short or
 * after it ended, tells nobody twice and leaves nobody out.
 *
 * Every recipient on the page is sent to, whatever happens to another; the first failure is thrown once
 * every one has been tried, so the job is tried again.
 */
final class SendHookNotificationPage extends QueuedJob
{
    /**
     * @param  string  $notificationKey  The notification's key.
     * @param  HookAnnouncement  $hook  The hook that caused it.
     * @param  NotificationPage  $page  The page.
     */
    public function __construct(
        public readonly string $notificationKey,
        public readonly HookAnnouncement $hook,
        public readonly NotificationPage $page,
    ) {}

    /**
     * Send to everyone on the page.
     *
     * @param  NotificationCatalogue  $catalogue  The notification.
     * @param  Notifier  $notifier  Sends each.
     * @param  Container  $container  Makes the notification's receivers.
     *
     * @throws \LogicException When the notification is not in the catalogue or is not handed out in pages.
     * @throws \Throwable The first failure of a send, once every other has been tried.
     */
    public function handle(NotificationCatalogue $catalogue, Notifier $notifier, Container $container): void
    {
        $entry = $catalogue->find($this->notificationKey) ?? throw new \LogicException("No notification has the key {$this->notificationKey}.");
        $receivers = $entry->receivers === null ? null : $container->make($entry->receivers);
        if (! $receivers instanceof PagedNotificationReceivers) {
            throw new \LogicException("The notification {$entry->key} is not handed out in pages.");
        }
        $failure = null;
        foreach ($receivers->getTargetsOnPage($entry, $this->hook, $this->page) as $target) {
            try {
                $notifier->send($entry->key, $target, $this->hook->hookId->value);
            } catch (\Throwable $thrown) {
                $failure ??= $thrown;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }
}
