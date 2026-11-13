<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

use App\Contracts\Capabilities\ChallengeProvider;
use App\Contracts\Capabilities\ProviderAbility;

/**
 * The optional abilities of a {@see ChallengeProvider} (docs/design.md INT-4, SEC-15).
 */
enum ChallengeProviderAbility: string implements ProviderAbility
{
    /** It can judge most callers without asking them to do anything. */
    case PassesWithoutAsking = 'passesWithoutAsking';
}
