<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Notifications\MessageOriginReader;
use App\Models\Notifications\Message;
use App\Support\Notifications\MessageWriter;
use Illuminate\Container\Attributes\Singleton;

/**
 * Who wrote each message of a page, read from the records that caused them (docs/design.md MSG-8, P3, P6). A
 * part that keeps such a record adds its reader once, from its own service provider's `boot()`: for the
 * notifications whose messages it causes, by their keys, or for the messages of a broadcast. The notifications
 * part names no other part, and nothing about a writer is kept on a message.
 *
 * A part adds a closure that makes its reader, so nothing a reader depends on is built at boot: it is made
 * the first time it is asked, and once. A notification has one reader, so two parts that would each read one
 * are refused at boot. One per process, so what the parts added is kept.
 */
#[Singleton]
final class MessageOrigins
{
    /** The name the reader of a broadcast's messages is kept under. */
    private const string BROADCASTS = 'broadcasts';

    /** @var array<string, string> The reader of each notification, by its key: the name under which its maker is kept. */
    private array $byNotification = [];

    /** @var array<string, \Closure(): MessageOriginReader> What makes each reader, by its name. */
    private array $makers = [];

    /** @var array<string, MessageOriginReader> Each reader made so far, by its name. */
    private array $made = [];

    /**
     * Add the reader of the messages some notifications send.
     *
     * @param  list<string>  $notificationKeys  The notifications whose origins it reads.
     * @param  \Closure(): MessageOriginReader  $reader  What makes the reader.
     *
     * @throws \LogicException When a notification has a reader already.
     */
    public function add(array $notificationKeys, \Closure $reader): void
    {
        $name = 'notifications:'.implode(',', $notificationKeys);
        foreach ($notificationKeys as $key) {
            if (isset($this->byNotification[$key])) {
                throw new \LogicException("The writer of the notification {$key} is read by two parts.");
            }
            $this->byNotification[$key] = $name;
        }
        $this->makers[$name] = $reader;
    }

    /**
     * Add the reader of the messages of a broadcast, whose origin is the broadcast.
     *
     * @param  \Closure(): MessageOriginReader  $reader  What makes the reader.
     *
     * @throws \LogicException When it is added twice.
     */
    public function addForBroadcasts(\Closure $reader): void
    {
        if (isset($this->makers[self::BROADCASTS])) {
            throw new \LogicException('The writer of a broadcast\'s messages is read by two parts.');
        }
        $this->makers[self::BROADCASTS] = $reader;
    }

    /**
     * Who wrote each of some messages, in one statement for each reader they need.
     *
     * @param  list<Message>  $messages  The messages.
     * @return array<int, MessageWriter> By the message's row key; one written by nobody, the system's, is left out.
     */
    public function writersOf(array $messages): array
    {
        $asked = [];
        foreach ($messages as $message) {
            $name = $message->broadcast_id !== null ? self::BROADCASTS : $this->byNotification[(string) $message->notification_key] ?? null;
            $origin = $message->broadcast_id !== null ? (string) $message->broadcast_id : $message->origin;
            if ($name !== null && $origin !== null && isset($this->makers[$name])) {
                $asked[$name][$message->id] = $origin;
            }
        }
        $writers = [];
        foreach ($asked as $name => $origins) {
            $found = $this->reader($name)->getWriters(array_values(array_unique($origins)));
            foreach ($origins as $messageKey => $origin) {
                if (isset($found[$origin])) {
                    $writers[$messageKey] = $found[$origin];
                }
            }
        }

        return $writers;
    }

    /**
     * How many statements the writers of a page are read in at most: one for each reader added.
     *
     * @return int<0, max>
     */
    public function mostStatements(): int
    {
        return count($this->makers);
    }

    /**
     * A reader, made once.
     *
     * @param  string  $name  Its name.
     */
    private function reader(string $name): MessageOriginReader
    {
        return $this->made[$name] ??= ($this->makers[$name])();
    }
}
