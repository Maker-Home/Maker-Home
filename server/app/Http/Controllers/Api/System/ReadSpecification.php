<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\System;

use App\Services\System\Specification;
use Illuminate\Http\JsonResponse;

/**
 * Read this specification (docs/design.md API-9): the API contract itself, as JSON, so a member writing
 * a script or a volunteer building a reader has everything in one place. A person reads it as a page at
 * `/specification`.
 */
final readonly class ReadSpecification
{
    /**
     * @param  Specification  $specification  The published contract.
     */
    public function __construct(private Specification $specification) {}

    /**
     * The contract, exactly as committed.
     *
     * @throws \RuntimeException When the contract cannot be read.
     */
    public function __invoke(): JsonResponse
    {
        return new JsonResponse($this->specification->text(), 200, [], 0, true);
    }
}
