<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\PathRecordResolver;
use App\Support\Integrations\InstalledProvider;

/**
 * Resolves `providerId` in a path (docs/design.md SEC-10): an installed provider, by its id. A provider
 * whose folder is gone, like one that never was, is not found, and so is one of a capability the API does
 * not name yet.
 */
final readonly class ProviderPathResolver implements PathRecordResolver
{
    /**
     * @param  ProviderRegistry  $registry  The installed providers.
     */
    public function __construct(private ProviderRegistry $registry) {}

    /**
     * The provider an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?InstalledProvider
    {
        if (preg_match('/^[0-9A-Za-z]{22}$/', $value) !== 1) {
            return null;
        }

        $provider = $this->registry->find($value);

        return $provider !== null && $provider->manifest->capability->listed() !== null ? $provider : null;
    }
}
