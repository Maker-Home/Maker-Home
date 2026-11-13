<?php

declare(strict_types=1);

namespace App\Enums\System;

/**
 * What the health address answers (docs/design.md OPS-4): whether the server can do its work. It says
 * nothing else, so it tells a stranger nothing about what is inside.
 */
enum HealthStatus: string
{
    /** The server answers and its database does. */
    case Ok = 'ok';

    /** The server answers and its database does not. */
    case Failing = 'failing';
}
