<?php

declare(strict_types=1);

namespace App\Services\SessionRequests;

use App\Contracts\PathRecordResolver;
use App\Models\SessionRequests\SessionRequest;

/**
 * Resolves `sessionRequestId` in a path to its session request (docs/design.md SEC-10): one the caller may not
 * reach is then answered as one that names nothing.
 */
final readonly class SessionRequestPathResolver implements PathRecordResolver
{
    /**
     * @param  SessionRequestReader  $reader  The requests.
     */
    public function __construct(private SessionRequestReader $reader) {}

    /**
     * The request an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?SessionRequest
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
