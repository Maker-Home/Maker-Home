<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\PathRecordResolver;
use App\Support\Imports\ImportRunRecord;

/**
 * Resolves `importRunId` in a path (docs/design.md SEC-10): a run, by its public id. Whether the caller
 * may reach it is the permission function's, asked next.
 */
final readonly class ImportRunPathResolver implements PathRecordResolver
{
    /**
     * @param  ImportRuns  $runs  The runs.
     */
    public function __construct(private ImportRuns $runs) {}

    /**
     * The run an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The records before it: none.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?ImportRunRecord
    {
        return $this->runs->find($value);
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
