<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

/**
 * What the core hands a provider out for (docs/design.md INT-15), so the registry alone decides which
 * states may take it. New work (a message to send, a backup to make, an import to run) goes only to a
 * provider in use. Work on what a provider already has (a challenge it issued, a person tied to its
 * account) also goes to one that is closing. A question about the past (a backup it holds, a delivery
 * record) also goes to one that is history only, and such a provider is then asked nothing that acts.
 */
enum ProviderWork
{
    case New;
    case Ongoing;
    case Past;

    /**
     * Whether a provider in a state may be handed this work.
     *
     * @param  ProviderState  $state  Its state.
     */
    public function allowedIn(ProviderState $state): bool
    {
        return match ($this) {
            self::New => $state->takesOnNew(),
            self::Ongoing => $state->takesOnNew() || $state === ProviderState::Closing,
            self::Past => $state->isHanded(),
        };
    }
}
