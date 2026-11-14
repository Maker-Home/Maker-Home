<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * Which page of what happened over a period the core asks a payment provider for (docs/design.md
 * PAY-51, PAY-61, SEC-45): from a moment, up to but not including another.
 */
final readonly class PaymentPeriodRequest
{
    /**
     * @param  \DateTimeImmutable  $from  The period's first moment.
     * @param  \DateTimeImmutable  $until  The moment after its last.
     * @param  PaymentPageRequest  $page  Which page.
     *
     * @throws \InvalidArgumentException When the period ends before it begins.
     */
    public function __construct(
        public \DateTimeImmutable $from,
        public \DateTimeImmutable $until,
        public PaymentPageRequest $page = new PaymentPageRequest,
    ) {
        if ($until <= $from) {
            throw new \InvalidArgumentException('A period ends after it begins.');
        }
    }
}
