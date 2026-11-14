<?php

declare(strict_types=1);

namespace Tests\Support\IntegrationKeys;

use App\Contracts\Notifications\Notifier;
use App\Support\Notifications\MessageNotYetSent;
use App\Support\Notifications\NotificationTarget;

/**
 * A notifier in front of the real one that cannot reach some people the first time each is sent
 * something, as a transport that is down for a while cannot, and hands everything else on.
 */
final class NotYetNotifier implements Notifier
{
    /** @var list<string> The public ids of the people the next send to each cannot reach. */
    public array $notYetFor = [];

    /**
     * @param  Notifier  $inner  The real notifier.
     */
    public function __construct(private readonly Notifier $inner) {}

    /**
     * Send, unless this is the first send to a person who cannot be reached yet.
     *
     * @param  string  $key  The notification's key.
     * @param  NotificationTarget  $target  The recipient and the values.
     * @param  string  $origin  What caused it.
     *
     * @throws MessageNotYetSent The first time for a person who cannot be reached yet.
     */
    #[\Override]
    public function send(string $key, NotificationTarget $target, string $origin): void
    {
        $index = array_search($target->recipient->person?->public_id, $this->notYetFor, true);
        if ($index !== false) {
            array_splice($this->notYetFor, (int) $index, 1);
            throw new MessageNotYetSent('The transport cannot take it now.');
        }
        $this->inner->send($key, $target, $origin);
    }
}
