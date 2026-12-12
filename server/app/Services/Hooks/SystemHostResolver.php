<?php

declare(strict_types=1);

namespace App\Services\Hooks;

use App\Contracts\Hooks\HostResolver;

/**
 * Resolves a host name with the system's own resolver (docs/design.md SEC-65): its IPv4 addresses as the
 * system resolves them, its hosts file included, and its IPv6 addresses from the name system.
 */
final readonly class SystemHostResolver implements HostResolver
{
    /**
     * Every address the name resolves to now.
     *
     * @param  string  $host  A host name.
     * @return list<string>
     */
    #[\Override]
    public function resolveAddresses(string $host): array
    {
        $addresses = gethostbynamel($host);
        $found = $addresses === false ? [] : $addresses;
        try {
            $records = dns_get_record($host, DNS_AAAA);
        } catch (\ErrorException) {
            // The name system did not answer: the IPv4 addresses, if any, are what there is.
            $records = false;
        }
        foreach ($records === false ? [] : $records as $record) {
            if (is_string($record['ipv6'] ?? null)) {
                $found[] = $record['ipv6'];
            }
        }

        return array_values(array_unique($found));
    }
}
