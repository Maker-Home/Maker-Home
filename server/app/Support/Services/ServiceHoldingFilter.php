<?php

declare(strict_types=1);

namespace App\Support\Services;

use App\Enums\Services\ServiceHoldingState;

/**
 * What a list of holdings of extra services keeps to (docs/design.md SVC-7, API-5): one service, one
 * holder, a state today, and a last paid day before a day, each optional.
 */
final readonly class ServiceHoldingFilter
{
    /**
     * @param  ?int  $serviceKey  Only holdings of this service, by its row key.
     * @param  ?int  $holderKey  Only holdings this person holds, by their row key.
     * @param  ?ServiceHoldingState  $state  Only holdings that stand so today.
     * @param  ?string  $expiringBefore  Only holdings active or in grace today whose last paid day is before
     *                                   this day, `Y-m-d`.
     */
    public function __construct(
        public ?int $serviceKey = null,
        public ?int $holderKey = null,
        public ?ServiceHoldingState $state = null,
        public ?string $expiringBefore = null,
    ) {}

    /**
     * Whether a holding read whole is kept, by what is derived of it.
     *
     * @param  ServiceHoldingView  $view  The holding.
     * @param  string  $today  Today, `Y-m-d`.
     */
    public function keeps(ServiceHoldingView $view, string $today): bool
    {
        $state = $view->stateOn($today);
        if ($this->state !== null && $state !== $this->state) {
            return false;
        }
        if ($this->expiringBefore !== null) {
            $paidThrough = $view->facts->paidThrough;

            return $paidThrough !== null && $paidThrough < $this->expiringBefore
                && in_array($state, [ServiceHoldingState::Active, ServiceHoldingState::Grace], true);
        }

        return true;
    }
}
