<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

/**
 * How a plugin failed at the boundary of its contract (docs/design.md INT-11).
 */
enum PluginFaultKind: string
{
    /** It threw. */
    case Threw = 'threw';

    /** It took longer than a plugin call may, or its call out timed out. */
    case TimedOut = 'timedOut';

    /** It answered with something its contract does not allow. */
    case Nonsense = 'nonsense';
}
