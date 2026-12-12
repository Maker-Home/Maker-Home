<?php

declare(strict_types=1);

namespace App\Services\Violations;

use App\Contracts\PathRecordResolver;
use App\Models\Violations\Violation;

/**
 * The violation a path's `violationId` names (docs/design.md VIO-7), judged by its own permission, limits and
 * relationships.
 */
final readonly class ViolationPathResolver implements PathRecordResolver
{
    /**
     * @param  Violations  $violations  The violations.
     */
    public function __construct(private Violations $violations) {}

    /**
     * The violation an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?Violation
    {
        return $this->violations->find($value);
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
