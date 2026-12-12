<?php

declare(strict_types=1);

namespace App\Contracts\Hooks;

/**
 * Turns a host name into the addresses it resolves to now (docs/design.md SEC-65): asked at every call
 * out, so a name that is pointed elsewhere after it was saved is checked again.
 */
interface HostResolver
{
    /**
     * Every address the name resolves to, IPv4 and IPv6, as text.
     *
     * @param  string  $host  A host name, never an address.
     * @return list<string> None when it does not resolve.
     */
    public function resolveAddresses(string $host): array;
}
