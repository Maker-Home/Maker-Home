<?php

declare(strict_types=1);

namespace App\Services\Closures;

use App\Contracts\PathRecordResolver;
use App\Models\Closures\Closure;

/**
 * Resolves `closureId` in a path to its closure (docs/design.md EVT-27, SEC-10).
 */
final readonly class ClosurePathResolver implements PathRecordResolver
{
    /**
     * @param  ClosureRepository  $closures  The closures.
     */
    public function __construct(private ClosureRepository $closures) {}

    /**
     * The closure an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?Closure
    {
        return $this->closures->find($value);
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
