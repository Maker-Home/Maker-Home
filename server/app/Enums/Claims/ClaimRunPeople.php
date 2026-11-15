<?php

declare(strict_types=1);

namespace App\Enums\Claims;

/**
 * Whom a run of invitations to claim sends to (docs/design.md MIG-4, W-72).
 */
enum ClaimRunPeople: string
{
    /** Those nobody has invited yet. */
    case NotInvited = 'notInvited';

    /** Those whose link ran out without a claim. */
    case LinkRanOut = 'linkRanOut';

    /** Both: everyone who has not claimed and holds no link that still works. */
    case Either = 'either';

    /**
     * Whether a person in a state is one this run sends to.
     *
     * @param  ClaimState  $state  Where they stand.
     */
    public function takes(ClaimState $state): bool
    {
        return match ($this) {
            self::NotInvited => $state === ClaimState::NotInvited,
            self::LinkRanOut => $state === ClaimState::LinkRanOut,
            self::Either => $state === ClaimState::NotInvited || $state === ClaimState::LinkRanOut,
        };
    }
}
