<?php

declare(strict_types=1);

namespace App\Support\Database;

use App\Enums\EnvironmentName;

/**
 * Which environment this process runs in ({@see EnvironmentName}), for the database commands that refuse
 * in production or run only in development.
 */
final readonly class RuntimeEnvironment
{
    /**
     * @param  EnvironmentName  $name  The environment.
     */
    public function __construct(public EnvironmentName $name) {}

    /**
     * Whether this is production, or an environment the system does not know, which is treated alike.
     */
    public function isProduction(): bool
    {
        return ! $this->isDevelopment();
    }

    /**
     * Whether this is a developer's machine or a test run.
     */
    public function isDevelopment(): bool
    {
        return $this->name->isDevelopment();
    }
}
