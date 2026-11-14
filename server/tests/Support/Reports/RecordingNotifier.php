<?php

declare(strict_types=1);

namespace Tests\Support\Reports;

use App\Contracts\Notifications\Notifier;
use App\Support\Notifications\NotificationTarget;
use Illuminate\Database\ConnectionInterface;

/**
 * A notifier that sends nothing and records what it was asked to send, refusing inside a transaction
 * as the real one does, and sending nothing twice for one origin.
 */
final class RecordingNotifier implements Notifier
{
    /** @var array<string, array{key: string, target: NotificationTarget}> What was sent, by origin. */
    public array $sent = [];

    /**
     * @param  ConnectionInterface  $database  Whether a transaction is open.
     */
    public function __construct(private readonly ConnectionInterface $database) {}

    /**
     * Record one send.
     *
     * @param  string  $key  The notification's key.
     * @param  NotificationTarget  $target  The recipient and the values.
     * @param  string  $origin  What makes a repeat a repeat.
     *
     * @throws \LogicException Inside a transaction.
     */
    #[\Override]
    public function send(string $key, NotificationTarget $target, string $origin): void
    {
        if ($this->database->transactionLevel() > 0) {
            throw new \LogicException('The notifier refuses inside a transaction.');
        }
        $this->sent[$origin] ??= ['key' => $key, 'target' => $target];
    }
}
