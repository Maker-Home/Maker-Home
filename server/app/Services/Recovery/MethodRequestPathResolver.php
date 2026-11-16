<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Contracts\PathRecordResolver;
use App\Models\Recovery\MethodRequest;

/**
 * Resolves `methodRequestId` in a path (docs/design.md SEC-10): a request that a person save a payment
 * method, by its public id. Whether the caller may reach it is the permission function's, asked next.
 */
final readonly class MethodRequestPathResolver implements PathRecordResolver
{
    /**
     * @param  MethodRequests  $requests  Finds the request.
     */
    public function __construct(private MethodRequests $requests) {}

    /**
     * The request an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The records before it, which do not narrow one.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?MethodRequest
    {
        return $this->requests->find($value);
    }
}
