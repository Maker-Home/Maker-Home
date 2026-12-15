<?php

declare(strict_types=1);

namespace App\Services\SessionChangeRequests;

use App\Contracts\PathRecordResolver;
use App\Models\SessionChangeRequests\SessionChangeRequest;

/**
 * Resolves `sessionChangeRequestId` in a path to its request to move or cancel a class (docs/design.md
 * SEC-10): one the caller may not reach is then answered as one that names nothing.
 */
final readonly class SessionChangeRequestPathResolver implements PathRecordResolver
{
    /**
     * @param  SessionChangeRequestReader  $reader  The requests.
     */
    public function __construct(private SessionChangeRequestReader $reader) {}

    /**
     * The request an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?SessionChangeRequest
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
