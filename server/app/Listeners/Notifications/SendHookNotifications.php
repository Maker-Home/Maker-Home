<?php

declare(strict_types=1);

namespace App\Listeners\Notifications;

use App\Contracts\Hooks\HookListener;
use App\Contracts\Notifications\NotificationReceivers;
use App\Contracts\Notifications\Notifier;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationCatalogue;
use Illuminate\Contracts\Container\Container;

/**
 * Sends the notifications a hook causes (docs/design.md NTF-1, INT-7): the notifications part's listener,
 * registered for every hook a notification of the catalogue names. For each such notification it asks
 * who is told and with what values, and sends to each, naming the hook as what caused it, so a hook
 * delivered twice tells nobody twice. It runs in a worker as the system.
 */
final readonly class SendHookNotifications implements HookListener
{
    /**
     * @param  NotificationCatalogue  $catalogue  The notifications.
     * @param  Notifier  $notifier  Sends each.
     * @param  Container  $container  Makes each notification's receivers.
     */
    public function __construct(
        private NotificationCatalogue $catalogue,
        private Notifier $notifier,
        private Container $container,
    ) {}

    /**
     * Send the hook's notifications.
     *
     * @param  HookAnnouncement  $hook  The hook.
     *
     * @throws \LogicException When a notification's receivers are not receivers.
     */
    #[\Override]
    public function handle(HookAnnouncement $hook): void
    {
        foreach ($this->catalogue->ofHook($hook->name) as $entry) {
            $receivers = $entry->receivers === null ? null : $this->container->make($entry->receivers);
            if (! $receivers instanceof NotificationReceivers) {
                throw new \LogicException("The notification {$entry->key} names no receivers.");
            }
            foreach ($receivers->targets($entry, $hook) as $target) {
                $this->notifier->send($entry->key, $target, $hook->hookId->value);
            }
        }
    }
}
