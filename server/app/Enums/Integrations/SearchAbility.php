<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

use App\Contracts\Capabilities\PluginAbility;
use App\Contracts\Capabilities\SearchInterface;

/**
 * The optional abilities of a {@see SearchInterface} (docs/design.md INT-4, ADM-13).
 */
enum SearchAbility: string implements PluginAbility
{
    /** It finds a word typed with a mistake in it, in a field that says a mistake is forgiven. */
    case ForgivesTypos = 'forgivesTypos';

    /** It says which words of each field matched, so a line can mark them. */
    case ReportsMatches = 'reportsMatches';

    /**
     * It makes, from the engine's first key, a key that may do no more than the plugin needs. A plugin that
     * declares it declares exactly one secret setting, which holds the key it makes: `mh search make-key`
     * keeps the key there.
     */
    case MakesNarrowKey = 'makesNarrowKey';
}
