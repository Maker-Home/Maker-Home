<?php

declare(strict_types=1);

namespace App\Services\IntegrationKeys;

use App\Contracts\PathRecordResolver;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Support\PublicId;

/**
 * Resolves `integrationKeyId` in a path (docs/design.md SEC-10): a key by its public id, revoked or not,
 * so a revoked key can still be read. An id that names no key is not found.
 */
final readonly class IntegrationKeyPathResolver implements PathRecordResolver
{
    /**
     * @param  IntegrationKeyService  $keys  The keys.
     */
    public function __construct(private IntegrationKeyService $keys) {}

    /**
     * The key an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?IntegrationKey
    {
        if (! PublicId::isWellFormed($value)) {
            return null;
        }

        return $this->keys->find($value);
    }

    /**
     * None: its id is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}
