<?php

declare(strict_types=1);

namespace App\Support\Payments;

use App\Models\Payments\PaymentMethod;
use App\Services\Payments\PaymentMethods;

/**
 * What follows a method becoming a person's saved one (docs/design.md PAY-9, PAY-34): a part that waits on
 * a saved method registers here, from its own service provider's `boot()`, under a name of its own, what
 * it does then, so everything overdue on the account is retried at once, each thing on its own case.
 * {@see PaymentMethods} tells every follow-up in the transaction that makes the method the saved one, a
 * replacement and a hand-over included. A follow-up writes records, orders charges and pushes jobs; it
 * never calls a provider.
 */
final class SavedMethodFollowUps
{
    /** @var array<string, \Closure(PaymentMethod): void> What follows, by the name of the part that registered it. */
    private array $followUps = [];

    /**
     * Register what follows a method becoming the saved one.
     *
     * @param  string  $name  The part's own name for it, unique.
     * @param  \Closure(PaymentMethod): void  $followUp  Told the method, inside the transaction that made it the saved one.
     *
     * @throws \LogicException When the name is registered already.
     */
    public function add(string $name, \Closure $followUp): void
    {
        if (isset($this->followUps[$name])) {
            throw new \LogicException("What follows a saved method is registered twice as {$name}.");
        }
        $this->followUps[$name] = $followUp;
    }

    /**
     * Tell every follow-up, in the order they were registered.
     *
     * @param  PaymentMethod  $method  The method that is now the saved one.
     */
    public function tell(PaymentMethod $method): void
    {
        foreach ($this->followUps as $followUp) {
            $followUp($method);
        }
    }

    /**
     * The names registered, in the order they were.
     *
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->followUps);
    }
}
