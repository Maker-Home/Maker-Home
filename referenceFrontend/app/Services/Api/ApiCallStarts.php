<?php

declare(strict_types=1);

namespace App\Services\Api;

/**
 * When each call of the round being sent together went out, for the development bar's timeline
 * (docs/design.md section 5.4). One is held for the application, as the request's log of calls is: the
 * transport begins it again with each round ({@see HttpApiTransport::sendTogether()}) and notes a call
 * at the moment the pool hands it to the network, and the recorder ({@see RecordingApiTransport}) reads
 * the round's moments by each call's key once the round is answered. A call of the round that was never
 * sent (one that could not be sent, one whose turn came too late, one with no token to go with) has none.
 * A call sent again in the same round, after a renewal, has the moment it went out again.
 */
final class ApiCallStarts
{
    /** @var array<array-key, float> When each call of the round went out, in seconds since the Unix epoch, by its key. */
    private array $sent = [];

    /**
     * Begin a round: forget when the calls of the last one went out.
     */
    public function beginRound(): void
    {
        $this->sent = [];
    }

    /**
     * Note that a call of the round goes out now.
     *
     * @param  array-key  $key  The call's key in its round.
     */
    public function sent(int|string $key): void
    {
        $this->sent[$key] = microtime(true);
    }

    /**
     * When a call of the round went out.
     *
     * @param  array-key  $key  The call's key in its round.
     * @return ?float Seconds since the Unix epoch; null for a call of the round that was not sent.
     */
    public function at(int|string $key): ?float
    {
        return $this->sent[$key] ?? null;
    }
}
