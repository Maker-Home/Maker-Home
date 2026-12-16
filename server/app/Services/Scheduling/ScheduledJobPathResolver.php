<?php

declare(strict_types=1);

namespace App\Services\Scheduling;

use App\Contracts\PathRecordResolver;
use App\Models\Scheduling\ScheduledJob;
use App\Support\PublicId;

/**
 * Resolves `scheduledJobId` in a path (docs/design.md SEC-10): a row of `scheduled_jobs`, by its public
 * id. A built-in job has no id, so none is ever found here.
 */
final readonly class ScheduledJobPathResolver implements PathRecordResolver
{
    /**
     * @param  ScheduledJobs  $jobs  The rows.
     */
    public function __construct(private ScheduledJobs $jobs) {}

    /**
     * The row an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?ScheduledJob
    {
        if (! PublicId::isWellFormed($value)) {
            return null;
        }

        return $this->jobs->find($value);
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
