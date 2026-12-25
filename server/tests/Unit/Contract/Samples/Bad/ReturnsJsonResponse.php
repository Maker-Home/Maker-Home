<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples\Bad;

use Illuminate\Http\JsonResponse;

/**
 * An operation that makes its own response, which declares nothing of its body.
 *
 * Its description, which every operation carries.
 */
final readonly class ReturnsJsonResponse
{
    /**
     * Something.
     */
    public function __invoke(): JsonResponse
    {
        return new JsonResponse(['anything' => true]);
    }
}
