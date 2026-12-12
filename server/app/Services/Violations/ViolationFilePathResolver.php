<?php

declare(strict_types=1);

namespace App\Services\Violations;

use App\Contracts\PathRecordResolver;
use App\Models\Violations\Violation;
use App\Support\Violations\ViolationFileInPath;

/**
 * The file of a violation a path's `violationFileId` names (docs/design.md VIO-2): one of the violation the
 * path names before it, and none of another's.
 */
final readonly class ViolationFilePathResolver implements PathRecordResolver
{
    /**
     * @param  ViolationFiles  $files  The violations' files.
     */
    public function __construct(private ViolationFiles $files) {}

    /**
     * The file an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The violation, under `violationId`.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?ViolationFileInPath
    {
        $violation = $resolvedBefore['violationId'] ?? null;
        if (! $violation instanceof Violation) {
            return null;
        }
        $file = $this->files->find($violation, $value);

        return $file === null ? null : new ViolationFileInPath($violation, $file);
    }

    /**
     * It narrows to the `violationId` before it.
     */
    #[\Override]
    public function parentParameter(): string
    {
        return 'violationId';
    }
}
