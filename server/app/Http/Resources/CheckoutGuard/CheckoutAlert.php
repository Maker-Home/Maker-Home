<?php

declare(strict_types=1);

namespace App\Http\Resources\CheckoutGuard;

use App\Enums\CheckoutGuard\CheckoutGuardSource;
use App\Enums\CheckoutGuard\CheckoutGuardThreshold;
use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\References;

/**
 * One count of the checkout guard at a number (SEC-12): every public form together at the
 * pause's number or past it, which paused public checkout; or one source at its own number, which refuses that source alone.
 */
#[Example(['source' => 'address', 'subject' => '203.0.113.7', 'starts' => 4, 'attempts' => 9, 'declines' => 7, 'threshold' => 'ownNumber', 'firstAt' => '2030-05-04T02:10:00Z', 'lastAt' => '2030-05-04T02:40:00Z'])]
final readonly class CheckoutAlert
{
    /**
     * @param  CheckoutGuardSource  $source  What was counted.
     * @param  ?string  $subject  The address (an IPv6 one as its /64), the link's id or the session's id;
     *                            null for an email address or a payment method, which are kept only as
     *                            fingerprints, for a payer, who is named in `payer`, and for every public
     *                            form together.
     * @param  ?Reference  $payer  The signed-in payer counted, for a payer's count, and only where the
     *                             caller may see the person's name; null otherwise.
     * @param  int  $starts  The checkouts the guard let start from it, from 0; always 0 for a payment
     *                       method, a session and every public form together, whose starts are not counted.
     * @param  int  $attempts  The outcomes noted, from 0.
     * @param  int  $declines  How many of them were declines, from 0.
     * @param  CheckoutGuardThreshold  $threshold  The highest number the count has reached.
     * @param  \DateTimeInterface  $firstAt  When the first of them was counted.
     * @param  \DateTimeInterface  $lastAt  When the last of them was counted.
     */
    public function __construct(
        public CheckoutGuardSource $source,
        public ?string $subject,
        #[References('person')] public ?Reference $payer,
        public int $starts,
        public int $attempts,
        public int $declines,
        public CheckoutGuardThreshold $threshold,
        public \DateTimeInterface $firstAt,
        public \DateTimeInterface $lastAt,
    ) {}
}
