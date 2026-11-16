<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendReauthentication;

use App\Contracts\Notifications\Notifier;
use App\Support\Notifications\NotificationTarget;
use Illuminate\Database\ConnectionInterface;
use Tests\Support\SignInPages\RecordingNotifier;

/**
 * A notifier that keeps what it is handed, as {@see RecordingNotifier} does, and refuses a send inside a
 * transaction, as the real one does (docs/design.md NTF-1): so an operation that sends a link is shown to
 * send it outside any.
 */
final readonly class OutsideTransactionNotifier implements Notifier
{
    /**
     * @param  RecordingNotifier  $recorded  Where what is sent is kept.
     * @param  ConnectionInterface  $database  Whether a transaction is open.
     */
    public function __construct(
        private RecordingNotifier $recorded,
        private ConnectionInterface $database,
    ) {}

    /**
     * Keep the notice, outside a transaction.
     *
     * @param  string  $key  The notice's key.
     * @param  NotificationTarget  $target  The recipient and the values.
     * @param  string  $origin  What caused it.
     *
     * @throws \LogicException When a transaction is open.
     */
    #[\Override]
    public function send(string $key, NotificationTarget $target, string $origin): void
    {
        if ($this->database->transactionLevel() > 0) {
            throw new \LogicException("The notification {$key} is sent outside any transaction.");
        }
        $this->recorded->send($key, $target, $origin);
    }
}
