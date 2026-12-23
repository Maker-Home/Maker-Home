<?php

declare(strict_types=1);

namespace App\Services\Api;

/**
 * When each call of the round being sent together went out, for the development bar's timeline (SEC-19).
 *
 * One is held for the application, as the request's log of calls is, and begun again with each round. A
 * call is noted at the moment it is handed to the network, by its key in the round. A call of the round that
 * was never sent (one that could not be sent, one whose turn came too late, one with no token to go with)
 * has none. A call sent again in the same round, after a renewal, has the moment it went out again.
 */
final class ApiCallStarts
{
    /** @var array<array-key, float> When each call of the round went out, in seconds since the Unix epoch, by its key. */
    private array $sent = [];

    /** Begin a round: forget when the calls of the last one went out. */
    public function beginRound(): void
    {
        $this->sent = [];
    }

    /** Note that the call of the round under that key goes out now. */
    public function sent(int|string $key): void
    {
        $this->sent[$key] = microtime(true);
    }

    /**
     * When the call of the round under that key went out.
     *
     * @return ?float Seconds since the Unix epoch; null for a call of the round that was not sent.
     */
    public function at(int|string $key): ?float
    {
        return $this->sent[$key] ?? null;
    }
}
