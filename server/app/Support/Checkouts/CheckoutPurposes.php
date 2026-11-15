<?php

declare(strict_types=1);

namespace App\Support\Checkouts;

use App\Enums\Checkouts\CheckoutPurpose;
use App\Models\Checkouts\Checkout;
use App\Support\Payments\ChargeFollowUps;

/**
 * What follows a checkout that was paid, by its purpose (decision 24 of the plan): the part that starts
 * checkouts of a purpose registers here, from its own service provider's `boot()`, how it makes its
 * records once the payment is taken, as joining makes its person and membership. It is told through the
 * charge's follow-up ({@see ChargeFollowUps}), in the transaction that records the payment, so it writes
 * records, announces hooks and pushes jobs, and never calls a plugin or the notifier. A purpose nobody
 * registered has nothing follow, as paying invoices already raised has not.
 */
final class CheckoutPurposes
{
    /** @var array<string, \Closure(Checkout): void> What follows a paid checkout, by its purpose's value. */
    private array $purposes = [];

    /**
     * Register what follows a paid checkout of a purpose.
     *
     * @param  CheckoutPurpose  $purpose  The purpose.
     * @param  \Closure(Checkout): void  $paid  Told each checkout of it once it is paid, inside that transaction.
     *
     * @throws \LogicException When the purpose is registered already.
     */
    public function add(CheckoutPurpose $purpose, \Closure $paid): void
    {
        if (isset($this->purposes[$purpose->value])) {
            throw new \LogicException("What follows a checkout of purpose {$purpose->value} is registered twice.");
        }
        $this->purposes[$purpose->value] = $paid;
    }

    /**
     * Tell the part of a checkout's purpose that it was paid.
     *
     * @param  Checkout  $checkout  The checkout, paid.
     */
    public function tellPaid(Checkout $checkout): void
    {
        $paid = $this->purposes[$checkout->purpose->value] ?? null;
        if ($paid !== null) {
            $paid($checkout);
        }
    }
}
