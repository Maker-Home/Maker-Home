<?php

declare(strict_types=1);

namespace Tests\Support\Closures;

use App\Contracts\Notifications\Notifier;
use App\Support\Notifications\NotificationTarget;

/**
 * The real notifier, with something a test has happen just before each send (docs/design.md NTF-1,
 * NTF-4): a closure lifted while a page is being sent, or a worker that dies partway through one. What it
 * is given is called with how many sends came before; when it throws, that send is not made.
 */
final class ScriptedNotifier implements Notifier
{
    /** How many sends were asked of it. */
    public int $asked = 0;

    /**
     * @param  Notifier  $inner  The real notifier.
     * @param  \Closure(int): void  $before  What happens before each send, given how many came before.
     */
    public function __construct(
        private readonly Notifier $inner,
        private readonly \Closure $before,
    ) {}

    /**
     * Do what the test asks, then send.
     *
     * @param  string  $key  The notification's key.
     * @param  NotificationTarget  $target  The recipient and the values.
     * @param  string  $origin  What caused it.
     */
    #[\Override]
    public function send(string $key, NotificationTarget $target, string $origin): void
    {
        ($this->before)($this->asked++);
        $this->inner->send($key, $target, $origin);
    }
}
