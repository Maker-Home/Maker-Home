<?php

declare(strict_types=1);

namespace App\Support\Database;

use App\Enums\EnvironmentName;

/**
 * Which environment this process runs in ({@see EnvironmentName}), for the database commands that refuse
 * in production or run only in development, with the variable that names it exactly as it is set.
 */
final readonly class RuntimeEnvironment
{
    /**
     * @param  EnvironmentName  $name  The environment.
     * @param  ?string  $variable  `MH_ENVIRONMENT` exactly as it is set; null when it is unset.
     */
    public function __construct(public EnvironmentName $name, public ?string $variable = null) {}

    /**
     * Whether the environment is named production in so many words: `MH_ENVIRONMENT` is exactly
     * `production`. An unset, empty, misspelt or unknown name, which {@see EnvironmentName} takes for
     * production so nothing that guards a real host is missed, is not: what writes to an outside system's
     * own records asks this, so such a name never writes (OPS-6, MIG-42).
     */
    public function namedProduction(): bool
    {
        return $this->variable === EnvironmentName::Production->value;
    }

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
