<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Contracts\Ledger\PaidLineHandler;
use App\Enums\Ledger\InvoiceLineKind;
use Closure;

/**
 * Which handler follows a paid line of each kind (docs/design.md PAY-24, decision 11 of the plan): one
 * for a kind at most, registered by the part that owns what lines of that kind are for, from its
 * service provider's `boot()`:
 *
 *     $this->app->make(PaidLineHandlers::class)->register(InvoiceLineKind::MembershipTerm, fn (): PaidLineHandler => $this->app->make(...));
 *
 * A kind nobody registers is paid with nothing following, as a fee raised by hand is. One per process,
 * bound as a singleton by the ledger part.
 */
final class PaidLineHandlers
{
    /** @var array<string, Closure(): PaidLineHandler> The factories, by kind. */
    private array $factories = [];

    /** @var array<string, PaidLineHandler> The handlers made, by kind. */
    private array $made = [];

    /**
     * Register the handler of one kind of line.
     *
     * @param  InvoiceLineKind  $kind  The kind.
     * @param  Closure(): PaidLineHandler  $factory  Makes the handler when it is first needed.
     *
     * @throws \LogicException When the kind has a handler already.
     */
    public function register(InvoiceLineKind $kind, Closure $factory): void
    {
        if (isset($this->factories[$kind->value])) {
            throw new \LogicException("A paid line of kind {$kind->value} has a handler already: one part owns what a kind is for.");
        }
        $this->factories[$kind->value] = $factory;
    }

    /**
     * The handler of a kind; null where nothing follows a paid line of it.
     *
     * @param  InvoiceLineKind  $kind  The kind.
     */
    public function of(InvoiceLineKind $kind): ?PaidLineHandler
    {
        if (! isset($this->factories[$kind->value])) {
            return null;
        }

        return $this->made[$kind->value] ??= ($this->factories[$kind->value])();
    }
}
