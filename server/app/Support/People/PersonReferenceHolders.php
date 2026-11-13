<?php

declare(strict_types=1);

namespace App\Support\People;

use App\Contracts\People\PersonReferenceHolder;
use Closure;

/**
 * Every part's {@see PersonReferenceHolder}, for a merge (docs/design.md MEM-14): registered once by
 * each part in its service provider's `boot()`, and asked in the order registered.
 *
 *     $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(MembershipReferences::class));
 */
final class PersonReferenceHolders
{
    /** @var list<Closure(): PersonReferenceHolder> */
    private array $factories = [];

    /** @var ?list<PersonReferenceHolder> */
    private ?array $made = null;

    /**
     * Register one part's holder.
     *
     * @param  Closure(): PersonReferenceHolder  $factory  Makes it when a merge first needs it.
     *
     * @throws \LogicException When a merge has already asked for the holders.
     */
    public function register(Closure $factory): void
    {
        if ($this->made !== null) {
            throw new \LogicException('A holder of references to people is registered while the application boots.');
        }
        $this->factories[] = $factory;
    }

    /**
     * Every holder, in the order registered.
     *
     * @return list<PersonReferenceHolder>
     */
    public function all(): array
    {
        return $this->made ??= array_map(static fn (Closure $factory): PersonReferenceHolder => $factory(), $this->factories);
    }
}
