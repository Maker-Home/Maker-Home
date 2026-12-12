<?php

declare(strict_types=1);

namespace Tests\Support\Api;

use App\Contracts\PathRecordResolver;

/**
 * Resolves `sampleId` from the sample book.
 */
final readonly class SamplePathResolver implements PathRecordResolver
{
    /**
     * @param  SampleRepository  $repository  The samples.
     */
    public function __construct(private SampleRepository $repository) {}

    /**
     * The sample an id names.
     *
     * @param  string  $value  The id.
     * @param  array<string, object>  $resolvedBefore  The records before it.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?SampleRecord
    {
        return $this->repository->find($value);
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
