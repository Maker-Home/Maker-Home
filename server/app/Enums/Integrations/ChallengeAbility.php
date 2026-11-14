<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

use App\Contracts\Capabilities\ChallengeInterface;
use App\Contracts\Capabilities\PluginAbility;

/**
 * The optional abilities of a {@see ChallengeInterface} (docs/design.md INT-4, SEC-15).
 */
enum ChallengeAbility: string implements PluginAbility
{
    /** It can judge most callers without asking them to do anything. */
    case PassesWithoutAsking = 'passesWithoutAsking';
}
