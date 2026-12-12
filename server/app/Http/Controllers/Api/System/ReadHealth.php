<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\System;

use App\Http\Resources\System\Health as HealthResource;
use App\Services\System\Health;

/**
 * Ask whether the server is up (docs/design.md OPS-4): a health address for monitoring, which says
 * nothing else about the system.
 */
final readonly class ReadHealth
{
    /**
     * @param  Health  $health  The server's health.
     */
    public function __construct(private Health $health) {}

    /**
     * Whether the server can do its work.
     */
    public function __invoke(): HealthResource
    {
        return new HealthResource($this->health->status());
    }
}
