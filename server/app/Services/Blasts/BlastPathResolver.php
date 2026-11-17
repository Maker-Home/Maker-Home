<?php

declare(strict_types=1);

namespace App\Services\Blasts;

use App\Contracts\PathRecordResolver;
use App\Models\Blasts\Blast;

/**
 * Resolves `blastId` in a path (docs/design.md SEC-10, MSG-4, MSG-7): a blast by its public id, with its
 * lists known, so a holding limited to a mailing list reaches it only where every list of it is under the
 * holding's limits. Whether the caller may reach it is the permission function's, asked next.
 */
final readonly class BlastPathResolver implements PathRecordResolver
{
    /**
     * @param  BlastBook  $blasts  The blasts.
     */
    public function __construct(private BlastBook $blasts) {}

    /**
     * The blast an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?Blast
    {
        return $this->blasts->find($value);
    }
}
