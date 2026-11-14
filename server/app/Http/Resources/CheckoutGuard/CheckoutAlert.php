<?php

declare(strict_types=1);

namespace App\Http\Resources\CheckoutGuard;

use App\Enums\CheckoutGuard\CheckoutGuardSource;

/**
 * One source whose declines in the guard's window reached the first number (docs/design.md SEC-12): it
 * puts a challenge on every checkout, and past the second number it paused public checkout.
 */
final readonly class CheckoutAlert
{
    /**
     * @param  CheckoutGuardSource  $source  What the declines were counted by.
     * @param  ?string  $subject  The address (an IPv6 one as its /64), the link's id or the event's id;
     *                            null for an email address or a payment method, which are kept only as
     *                            fingerprints.
     * @param  int  $attempts  The checkouts that ended in the window, from 1.
     * @param  int  $declines  How many of them were declined, from 1.
     * @param  bool  $pauseReached  Whether the declines reached the second number, at which public
     *                              checkout pauses by itself.
     * @param  \DateTimeInterface  $firstAt  When the first of them ended.
     * @param  \DateTimeInterface  $lastAt  When the last of them ended.
     */
    public function __construct(
        public CheckoutGuardSource $source,
        public ?string $subject,
        public int $attempts,
        public int $declines,
        public bool $pauseReached,
        public \DateTimeInterface $firstAt,
        public \DateTimeInterface $lastAt,
    ) {}
}
