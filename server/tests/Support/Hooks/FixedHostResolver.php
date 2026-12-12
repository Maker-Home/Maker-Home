<?php

declare(strict_types=1);

namespace Tests\Support\Hooks;

use App\Contracts\Hooks\HostResolver;

/**
 * Host names resolved as the test says, and every other name to nothing: no test asks the name system.
 */
final class FixedHostResolver implements HostResolver
{
    /**
     * @param  array<string, list<string>>  $addresses  Each host name to what it resolves to.
     */
    public function __construct(private array $addresses = []) {}

    /**
     * Point a name at addresses from now on.
     *
     * @param  string  $host  The name.
     * @param  list<string>  $addresses  What it resolves to.
     */
    public function point(string $host, array $addresses): void
    {
        $this->addresses[$host] = $addresses;
    }

    /**
     * What the name resolves to.
     *
     * @param  string  $host  The name.
     * @return list<string>
     */
    #[\Override]
    public function resolveAddresses(string $host): array
    {
        return $this->addresses[$host] ?? [];
    }
}
