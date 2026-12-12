<?php

declare(strict_types=1);

namespace App\Listeners\Notifications;

use App\Contracts\Hooks\HookListener;
use App\Contracts\Notifications\NotificationReceivers;
use App\Contracts\Notifications\Notifier;
use App\Contracts\Notifications\PagedNotificationReceivers;
use App\Jobs\Notifications\SendHookNotificationPage;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationCatalogue;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Container\Container;

/**
 * Sends the notifications a hook causes (docs/design.md NTF-1, INT-7, NTF-9): the notifications part's
 * listener, registered for every hook a notification of the catalogue names. For each such notification
 * whose facts the hook carries, it asks who is told and with what values, and sends to each, naming the
 * hook as what caused it, so a hook delivered twice tells nobody twice. It runs in a worker as the
 * system.
 *
 * Every recipient is sent to, whatever happens to another: a recipient whose send throws holds up
 * nobody after it. The first failure is thrown once every one has been tried, so the job is tried
 * again, and the retry sends nothing twice to the recipients already told.
 *
 * A notification whose receivers can be many people ({@see PagedNotificationReceivers}) is not sent here:
 * each of its pages is pushed, in order, as a job of its own ({@see SendHookNotificationPage}), so the
 * listener's run stays short whatever their number. A run again pushes the pages again, and they tell
 * nobody twice.
 */
final readonly class SendHookNotifications implements HookListener
{
    /**
     * @param  NotificationCatalogue  $catalogue  The notifications.
     * @param  Notifier  $notifier  Sends each.
     * @param  Container  $container  Makes each notification's receivers.
     * @param  Dispatcher  $jobs  Pushes each page of a notification handed out in pages.
     */
    public function __construct(
        private NotificationCatalogue $catalogue,
        private Notifier $notifier,
        private Container $container,
        private Dispatcher $jobs,
    ) {}

    /**
     * Send the hook's notifications.
     *
     * @param  HookAnnouncement  $hook  The hook.
     *
     * @throws \Throwable The first failure of a notification's receivers, of a hand-out of its pages or of
     *                    a send, once every other has been tried.
     */
    #[\Override]
    public function handle(HookAnnouncement $hook): void
    {
        $failure = null;
        foreach ($this->catalogue->ofHook($hook->name) as $entry) {
            if (! $entry->isFor($hook->details, $hook->ids)) {
                continue;
            }
            try {
                $receivers = $entry->receivers === null ? null : $this->container->make($entry->receivers);
                if (! $receivers instanceof NotificationReceivers) {
                    throw new \LogicException("The notification {$entry->key} names no receivers.");
                }
                if ($receivers instanceof PagedNotificationReceivers) {
                    foreach ($receivers->getPages($entry, $hook) as $page) {
                        $this->jobs->dispatch(new SendHookNotificationPage($entry->key, $hook, $page));
                    }

                    continue;
                }
                $targets = $receivers->getTargets($entry, $hook);
            } catch (\Throwable $thrown) {
                $failure ??= $thrown;

                continue;
            }
            foreach ($targets as $target) {
                try {
                    $this->notifier->send($entry->key, $target, $hook->hookId->value);
                } catch (\Throwable $thrown) {
                    $failure ??= $thrown;
                }
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }
}
