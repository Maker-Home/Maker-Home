<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Badge;

use Illuminate\Http\JsonResponse;
use Psr\Clock\ClockInterface;

/**
 * `GET /portal/badge/time`: the frontend's clock, for the badge page to correct the phone's by
 * (docs/design.md section 10.3): a code names the moment it was made, and the server refuses one more
 * than 15 seconds old or 5 ahead of its clock, so a phone whose clock is off would make codes that never
 * work. It is the frontend's own clock, which stands for the server's: the server gives no time of its
 * own, and both hosts keep the same time.
 *
 * It is answered to anyone, opens no session and is never stored: `{"now": <milliseconds since the
 * epoch>}`.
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
