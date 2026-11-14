<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Enums\Notifications\Channel;
use Closure;

/**
 * The channels a step of a sequence may go on, while that step is being sent (docs/design.md NTF-4,
 * PAY-23): the sender of steps names them for the step's origin around its call of the notifier, and the
 * one decider of channels reads them there, so a step goes on its own channels, of the notification's,
 * and no others. A send is made at once, in the process that asks, so what is named here lasts exactly
 * as long as the send. One per process, bound as a singleton.
 */
final class SequenceStepChannels
{
    /** @var array<string, list<Channel>> The channels of each step being sent, by its origin. */
    private array $sending = [];

    /**
     * Run a send with a step's channels named for its origin.
     *
     * @template TResult
     *
     * @param  string  $origin  The step's origin, which its messages are sent for.
     * @param  list<Channel>  $channels  The channels it may go on, in their order.
     * @param  Closure(): TResult  $send  The send.
     * @return TResult What the send answers.
     */
    public function during(string $origin, array $channels, Closure $send): mixed
    {
        $this->sending[$origin] = $channels;
        try {
            return $send();
        } finally {
            unset($this->sending[$origin]);
        }
    }

    /**
     * The channels of the step being sent for an origin; null for an origin that is no step's.
     *
     * @param  ?string  $origin  The origin.
     * @return ?list<Channel>
     */
    public function of(?string $origin): ?array
    {
        return $origin === null ? null : ($this->sending[$origin] ?? null);
    }
}
