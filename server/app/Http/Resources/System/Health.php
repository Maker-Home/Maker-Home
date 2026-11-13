<?php

declare(strict_types=1);

namespace App\Http\Resources\System;

use App\Enums\System\HealthStatus;

/**
 * The health address's answer (docs/design.md OPS-4): whether the server is up, and nothing else.
 */
final readonly class Health
{
    /**
     * @param  HealthStatus  $status  Whether the server can do its work.
     */
    public function __construct(public HealthStatus $status) {}
}
