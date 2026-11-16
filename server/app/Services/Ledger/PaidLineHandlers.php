<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Contracts\Ledger\PaidLineHandler;
use App\Enums\Ledger\InvoiceLineType;
use Closure;

/**
 * Which handler follows a paid line of each type (docs/design.md PAY-24, decision 11 of the plan): one
 * for a type at most, registered by the part that owns what lines of that type are for, from its
 * service provider's `boot()`:
 *
 *     $this->app->make(PaidLineHandlers::class)->register(InvoiceLineType::MembershipTerm, fn (): PaidLineHandler => $this->app->make(...));
 *
 * A type nobody registers is paid with nothing following, as a fee raised by hand is. One per process,
 * bound as a singleton by the ledger part.
 */
final class PaidLineHandlers
{
    /** @var array<string, Closure(): PaidLineHandler> The factories, by type. */
    private array $factories = [];

    /** @var array<string, PaidLineHandler> The handlers made, by type. */
    private array $made = [];

    /**
     * Register the handler of one type of line.
     *
     * @param  InvoiceLineType  $type  The type.
     * @param  Closure(): PaidLineHandler  $factory  Makes the handler when it is first needed.
     *
     * @throws \LogicException When the type has a handler already.
     */
    public function register(InvoiceLineType $type, Closure $factory): void
    {
        if (isset($this->factories[$type->value])) {
            throw new \LogicException("A paid line of type {$type->value} has a handler already: one part owns what a type is for.");
        }
        $this->factories[$type->value] = $factory;
    }

    /**
     * The handler of a type; null where nothing follows a paid line of it.
     *
     * @param  InvoiceLineType  $type  The type.
     */
    public function of(InvoiceLineType $type): ?PaidLineHandler
    {
        if (! isset($this->factories[$type->value])) {
            return null;
        }

        return $this->made[$type->value] ??= ($this->factories[$type->value])();
    }
}
