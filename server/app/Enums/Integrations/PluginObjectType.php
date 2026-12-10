<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

/**
 * How a typed object of the plugin interfaces is used (docs/design.md INT-19).
 */
enum PluginObjectType: string
{
    /** A method of an interface takes it. */
    case Request = 'request';

    /** A method of an interface answers it. */
    case Result = 'result';

    /** It stands inside another object alone. */
    case Value = 'value';
}
