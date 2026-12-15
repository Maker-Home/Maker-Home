<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\PathRecordResolver;
use App\Models\Registrations\SignatureRequest;

/**
 * Resolves `signatureRequestId` in a path to its signature request (docs/design.md AGR-6, SEC-10). Its id
 * alone is no credential: the read asks its secret, or that the caller reads the session's roster.
 */
final readonly class SignatureRequestPathResolver implements PathRecordResolver
{
    /**
     * @param  SignatureRequests  $requests  The requests.
     */
    public function __construct(private SignatureRequests $requests) {}

    /**
     * The request an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?SignatureRequest
    {
        return $this->requests->find($value);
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
