<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

use App\Support\Notifications\MessageNotYetSent;
use App\Support\Notifications\NotificationTarget;

/**
 * Sends a notification of the catalogue (docs/design.md NTF-1, NTF-6, MSG-8): the one way a message is
 * sent to a person by the system. A hook's notifications are sent by the notifications part's listener
 * through it; a part that sends one by itself, such as an emailed sign-in link, calls it outside any
 * transaction, since a transport is called before it returns, and it throws when one is open.
 *
 * Which channels are tried comes from the catalogue, the person's preferences, the do-not-send list and
 * the caps; a channel that fails falls back to the next one allowed; each message is recorded with its
 * plain parameters and never its secret ones. The same origin, notification and recipient send nothing
 * twice, so a hook delivered twice tells nobody twice, and a send that a transport could not take now
 * is made again by calling again with the same origin, as a job tried again does.
 */
interface Notifier
{
    /**
     * Send one notification to one recipient.
     *
     * @param  string  $key  The notification's key.
     * @param  NotificationTarget  $target  The recipient and the values.
     * @param  string  $origin  The public id of what caused it, such as the hook: what makes a repeat a repeat.
     *
     * @throws \LogicException When no notification has the key, a transaction is open, or the recipient
     *                         is not of the notification's audience.
     * @throws MessageNotYetSent When a transport could not take a message now: it waits, and is handed
     *                           over again by a call with the same origin.
     */
    public function send(string $key, NotificationTarget $target, string $origin): void;
}
