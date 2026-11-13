<?php

declare(strict_types=1);

namespace App\Support\Database;

/**
 * Which environment this process runs in, as `MH_ENVIRONMENT` names it with Laravel's words, for the
 * database commands that refuse in production or run only in development.
 */
final readonly class RuntimeEnvironment
{
    /**
     * @param  string  $name  `local`, `testing` or `production`; anything else is treated as production.
     */
    public function __construct(public string $name) {}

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
        return in_array($this->name, ['local', 'testing'], true);
    }
}
