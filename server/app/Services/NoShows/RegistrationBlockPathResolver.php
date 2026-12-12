<?php

declare(strict_types=1);

namespace App\Services\NoShows;

use App\Contracts\PathRecordResolver;
use App\Models\NoShows\RegistrationBlock;

/**
 * Resolves `registrationBlockId` in a path to its block from registering (docs/design.md SEC-10): one the
 * caller may not reach, its person's name among it, is then answered as one that names nothing.
 */
final readonly class RegistrationBlockPathResolver implements PathRecordResolver
{
    /**
     * @param  RegistrationBlockRecords  $records  The blocks.
     */
    public function __construct(private RegistrationBlockRecords $records) {}

    /**
     * The block an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?RegistrationBlock
    {
        return $this->records->find($value);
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
