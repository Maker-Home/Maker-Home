<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\ClaimHeldBack;
use App\ApiClient\ClaimRunPeople;
use App\ApiClient\ClaimState;
use App\ApiClient\ClaimStateEntry;

/**
 * What the Claiming page says of a person the move brought (docs/design.md MIG-4, W-72): where they
 * stand in claiming their record, why no invitation goes to them, and whom a run sends to, in plain
 * words. Every word is worked out from what the API answered, and decides nothing.
 */
final readonly class ClaimWords
{
    /**
     * Where a person stands, in words: the state the server worked out, or the text of one a newer
     * server sent, read as words.
     *
     * @param  ClaimState|string  $state  The state.
     */
    public static function state(ClaimState|string $state): string
    {
        return match ($state) {
            ClaimState::Claimed => 'Claimed',
            ClaimState::Invited => 'Invited',
            ClaimState::Sending => 'Sending',
            ClaimState::LinkRanOut => 'Link ran out',
            ClaimState::NotInvited => 'Not invited',
            ClaimState::HeldBack => 'Held back',
            default => Words::of($state),
        };
    }

    /**
     * Why no invitation goes to a person, in words.
     *
     * @param  ClaimHeldBack|string  $reason  The reason, as a case of the client's enum or as the text the API sent.
     */
    public static function heldBack(ClaimHeldBack|string $reason): string
    {
        return match ($reason) {
            ClaimHeldBack::NoAddressOnFile => 'No email address on file',
            ClaimHeldBack::NotSeenRecently => 'Not seen for too long, so the address may be someone else\'s now',
            ClaimHeldBack::SignsInAlready => 'Signs in already',
            ClaimHeldBack::MayNotSignIn => 'May not sign in now',
            default => Words::of($reason),
        };
    }

    /**
     * Whom a run sends to, in words, as the run's form offers it.
     *
     * @param  ClaimRunPeople  $whom  The choice.
     */
    public static function whom(ClaimRunPeople $whom): string
    {
        return match ($whom) {
            ClaimRunPeople::NotInvited => 'People nobody has invited yet',
            ClaimRunPeople::LinkRanOut => 'People whose link ran out',
            ClaimRunPeople::Either => 'Both of them',
        };
    }

    /**
     * Whom a run sends to, in words that follow "To" in a sentence.
     *
     * @param  ClaimRunPeople  $whom  The choice.
     */
    public static function sentTo(ClaimRunPeople $whom): string
    {
        return match ($whom) {
            ClaimRunPeople::NotInvited => 'people nobody has invited yet',
            ClaimRunPeople::LinkRanOut => 'people whose link ran out',
            ClaimRunPeople::Either => 'people nobody has invited yet and people whose link ran out',
        };
    }

    /**
     * The words of the button that sends one person the link, or null where none is sent from the row:
     * only a person nobody has invited, or whose link ran out, is sent one.
     *
     * @param  ClaimStateEntry  $entry  The person's row.
     */
    public static function sendLabel(ClaimStateEntry $entry): ?string
    {
        return match ($entry->state) {
            ClaimState::NotInvited => 'Send the link',
            ClaimState::LinkRanOut => 'Send a new link',
            default => null,
        };
    }
}
