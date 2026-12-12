<?php

declare(strict_types=1);

namespace App\Services\Violations;

use App\Contracts\PathRecordResolver;
use App\Models\Violations\ViolationType;

/**
 * The violation type a path's `violationTypeId` names, retired or not (docs/design.md VIO-1).
 */
final readonly class ViolationTypePathResolver implements PathRecordResolver
{
    /**
     * @param  ViolationTypes  $types  The types.
     */
    public function __construct(private ViolationTypes $types) {}

    /**
     * The type an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?ViolationType
    {
        return $this->types->find($value);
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
