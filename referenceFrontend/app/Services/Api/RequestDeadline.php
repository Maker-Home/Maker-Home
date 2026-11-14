<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Http\Middleware\TraceRequest;
use Illuminate\Log\Context\Repository;
use Psr\Clock\ClockInterface;

/**
 * The one deadline of a request to the frontend, for every call it makes to the server (docs/design.md
 * API-15, R128): a time from the request's start, under the web server's limit (config/frontend.php).
 * The web server gives up at its limit and PHP runs on after it, still holding the lock on the browser's
 * session, so nothing but this ends a request whose calls are slow. Each call's wait is cut to the time
 * left, and a call is not made at all once too little is left: the caller answers it as unavailable.
 *
 * The start is noted in Laravel's context, hidden from the log, by the first step every request passes
 * ({@see TraceRequest}), before the request waits for its session's lock, so the wait
 * counts. Where no start was noted (a command, a unit test) the deadline is reckoned from the first ask.
 */
final readonly class RequestDeadline
{
    /** The hidden context key of the moment the request started, in seconds since the Unix epoch. */
    public const string STARTED = 'request.startedAt';

    /** The least time a call is made with, in seconds: with less left it would only be cut off. */
    public const float LEAST_SECONDS = 1.0;

    /**
     * @param  ClockInterface  $clock  The time.
     * @param  Repository  $context  Laravel's context, for the request.
     * @param  int  $seconds  How long after its start a request's calls must end, in seconds.
     */
    public function __construct(
        private ClockInterface $clock,
        private Repository $context,
        private int $seconds,
    ) {}

    /**
     * Note that the request starts now.
     */
    public function start(): void
    {
        $this->context->addHidden(self::STARTED, $this->now());
    }

    /**
     * How long the request has left for its calls, in seconds; zero or less once it is past.
     */
    public function secondsLeft(): float
    {
        $started = $this->context->getHidden(self::STARTED);
        if (! is_float($started)) {
            $started = $this->now();
            $this->context->addHidden(self::STARTED, $started);
        }

        return $started + $this->seconds - $this->now();
    }

    /**
     * How long one call may wait: its own longest, cut to the time left.
     *
     * @param  int  $longest  The call's own longest wait, in seconds.
     * @return ?float The wait in seconds; null when too little is left to make the call.
     */
    public function waitFor(int $longest): ?float
    {
        $left = $this->secondsLeft();

        return $left < self::LEAST_SECONDS ? null : min((float) $longest, $left);
    }

    /**
     * Whether the request has a whole wait left: for a call that must never be cut off.
     *
     * @param  int  $seconds  The wait, in seconds.
     */
    public function hasRoomFor(int $seconds): bool
    {
        return $this->secondsLeft() >= $seconds;
    }

    /**
     * The clock's moment, in seconds since the Unix epoch, to the microsecond.
     */
    private function now(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }
}
