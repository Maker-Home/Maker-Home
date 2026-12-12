<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

/**
 * How a line about a plugin reads (docs/design.md R575): a line with no tone is plain.
 */
enum DetailTone: string
{
    /** All is as it should be. */
    case Good = 'good';

    /** Something wants a look. */
    case Warning = 'warning';

    /** Something is wrong. */
    case Fault = 'fault';
}
