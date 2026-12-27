<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

/**
 * How a fact about a plugin, or a cell of its page, reads (INT-6): one with no tone is plain.
 */
enum PluginTone: string
{
    /** All is as it should be. */
    case Good = 'good';

    /** Something wants a look. */
    case Warning = 'warning';

    /** Something is wrong. */
    case Fault = 'fault';
}
