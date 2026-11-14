<?php

declare(strict_types=1);

namespace App\Http\Resources\CheckoutGuard;

/**
 * One page of the sources the checkout guard is alerting on (docs/design.md SEC-12, API-5).
 */
final readonly class CheckoutAlertList
{
    /**
     * @param  list<CheckoutAlert>  $items  The sources, the one declined last first.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
