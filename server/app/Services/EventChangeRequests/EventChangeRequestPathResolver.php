<?php

declare(strict_types=1);

namespace App\Services\EventChangeRequests;

use App\Contracts\PathRecordResolver;
use App\Models\EventChangeRequests\EventChangeRequest;

/**
 * Resolves `eventChangeRequestId` in a path to its request to move or cancel a class (docs/design.md
 * SEC-10): one the caller may not reach is then answered as one that names nothing.
 */
final readonly class EventChangeRequestPathResolver implements PathRecordResolver
{
    /**
     * @param  EventChangeRequestReader  $reader  The requests.
     */
    public function __construct(private EventChangeRequestReader $reader) {}

    /**
     * The request an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?EventChangeRequest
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
