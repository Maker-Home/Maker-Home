<?php

declare(strict_types=1);

namespace Tests\Support\Notifications;

use App\Contracts\Capabilities\SentMessage;
use App\Contracts\NamedLock;
use App\Services\Notifications\MessageDelivery;
use App\Services\Notifications\MessageRecords;
use App\Support\Notifications\KeptContent;
use Illuminate\Database\ConnectionInterface;

/**
 * The lock a message is handed over under, as it is met by a run that read the message waiting while
 * another run was handing it over (docs/design.md MSG-8, R101): taking it marks the message sent, as the
 * other run did before it let the lock go, and then answers that it was taken. Every other lock is the
 * real one's.
 */
final readonly class SentByAnotherRunLock implements NamedLock
{
    /**
     * @param  NamedLock  $locks  The real locks.
     * @param  MessageRecords  $records  Marks the message sent.
     * @param  int  $pluginRecordId  The transport the other run handed it to.
     */
    public function __construct(
        private NamedLock $locks,
        private MessageRecords $records,
        private int $pluginRecordId,
    ) {}

    /**
     * The real lock.
     *
     * @param  string  $name  The lock's name.
     * @param  float  $waitSeconds  How long to wait.
     * @param  ?ConnectionInterface  $connection  The connection.
     */
    #[\Override]
    public function acquireForTransaction(string $name, float $waitSeconds, ?ConnectionInterface $connection = null): bool
    {
        return $this->locks->acquireForTransaction($name, $waitSeconds, $connection);
    }

    /**
     * For a message's lock, mark the message sent first, as the run that held the lock did.
     *
     * @param  string  $name  The lock's name.
     * @param  float  $waitSeconds  How long to wait.
     */
    #[\Override]
    public function acquireForSession(string $name, float $waitSeconds): bool
    {
        if (str_starts_with($name, MessageDelivery::LOCK)) {
            $message = $this->records->find(substr($name, strlen(MessageDelivery::LOCK)));
            if ($message !== null) {
                $this->records->markSent($message, $this->pluginRecordId, new SentMessage('sent-by-another-run', new \DateTimeImmutable), new KeptContent(null, 'Sent by another run.'));
            }
        }

        return $this->locks->acquireForSession($name, $waitSeconds);
    }

    /**
     * The real lock.
     *
     * @param  string  $name  The lock's name.
     */
    #[\Override]
    public function releaseForSession(string $name): bool
    {
        return $this->locks->releaseForSession($name);
    }

    /**
     * The real lock.
     *
     * @param  string  $name  The lock's name.
     */
    #[\Override]
    public function isHeld(string $name): bool
    {
        return $this->locks->isHeld($name);
    }
}
