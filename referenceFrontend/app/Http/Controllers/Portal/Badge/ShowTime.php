<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Badge;

use Illuminate\Http\JsonResponse;
use Psr\Clock\ClockInterface;

/**
 * `GET /portal/badge/time`: the frontend's clock, in milliseconds since the epoch, for the badge page to
 * correct the phone's by (ACC-5).
 *
 * A code names the moment it was made, and the server refuses one too old or too far ahead of its clock, so a
 * phone whose clock is off would make codes that never work. The frontend's own clock stands for the server's,
 * since the server gives no time of its own and both hosts keep the same time. It is answered to anyone, opens
 * no session and is never stored.
 */
final readonly class ShowTime
{
    /**
     * @param  ClockInterface  $clock  The frontend's clock.
     */
    public function __construct(private ClockInterface $clock) {}

    /**
     * The time.
     */
    public function __invoke(): JsonResponse
    {
        return new JsonResponse(['now' => (int) $this->clock->now()->format('Uv')], 200, ['Cache-Control' => 'no-store']);
    }
}
