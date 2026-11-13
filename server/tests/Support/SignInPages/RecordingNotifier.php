<?php

declare(strict_types=1);

namespace Tests\Support\SignInPages;

use App\Contracts\Notifications\Notifier;
use App\Support\Notifications\NotificationTarget;

/**
 * A notifier that sends nothing and keeps what it was handed (docs/design.md NTF-1): the notice's key,
 * its recipient and its values, plain and secret, and the origin, so a test can open the link a message
 * would have carried.
 */
final class RecordingNotifier implements Notifier
{
    /** @var list<array{key: string, target: NotificationTarget, origin: string}> Every notice handed over, in order. */
    public array $sent = [];

    /**
     * Keep the notice.
     *
     * @param  string  $key  The notice's key.
     * @param  NotificationTarget  $target  The recipient and the values.
     * @param  string  $origin  What caused it.
     */
    #[\Override]
    public function send(string $key, NotificationTarget $target, string $origin): void
    {
        $this->sent[] = ['key' => $key, 'target' => $target, 'origin' => $origin];
    }

    /**
     * The notices of one key sent to one address, in order.
     *
     * @param  string  $key  The notice's key.
     * @param  string  $address  The address.
     * @return list<NotificationTarget>
     */
    public function to(string $key, string $address): array
    {
        $found = [];
        foreach ($this->sent as $sent) {
            if ($sent['key'] === $key && $sent['target']->recipient->email === $address) {
                $found[] = $sent['target'];
            }
        }

        return $found;
    }
}
