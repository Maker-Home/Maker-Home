<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Which environment a process runs in, as `MH_ENVIRONMENT` names it with Laravel's words: the one reader
 * of that variable's value (docs/design.md SEC-4, OPS-24).
 *
 * A name that is unset, empty or not one of the three is production, so reaching real systems never
 * depends on remembering to say so, and every reader of the variable, the configuration, the database
 * commands, the test bootstrap and `mh update`, agrees on what production is.
 */
enum EnvironmentName: string
{
    /** A developer's machine. */
    case Local = 'local';

    /** A test run. */
    case Testing = 'testing';

    /** A real host, and anything the system does not know. */
    case Production = 'production';

    /**
     * The environment a variable's value names.
     *
     * @param  ?string  $value  The value of `MH_ENVIRONMENT`, or null when it is unset.
     */
    public static function fromVariable(?string $value): self
    {
        return self::tryFrom($value ?? '') ?? self::Production;
    }

    /**
     * Whether this is a developer's machine or a test run.
     */
    public function isDevelopment(): bool
    {
        return $this !== self::Production;
    }
}
