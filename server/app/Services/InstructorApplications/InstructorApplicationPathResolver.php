<?php

declare(strict_types=1);

namespace App\Services\InstructorApplications;

use App\Contracts\PathRecordResolver;
use App\Models\InstructorApplications\InstructorApplication;

/**
 * Resolves `instructorApplicationId` in a path to its instructor application (docs/design.md SEC-10): one
 * the caller may not reach is then answered as one that names nothing.
 */
final readonly class InstructorApplicationPathResolver implements PathRecordResolver
{
    /**
     * @param  InstructorApplicationReader  $reader  The applications.
     */
    public function __construct(private InstructorApplicationReader $reader) {}

    /**
     * The application an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?InstructorApplication
    {
        return $this->reader->find($value);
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
