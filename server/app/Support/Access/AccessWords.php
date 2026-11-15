<?php

declare(strict_types=1);

namespace App\Support\Access;

use App\Enums\Access\AccessNotice;
use App\Enums\Access\AccessReason;
use App\Services\Access\AccessDecision;

/**
 * The words a reader shows for an answer of {@see AccessDecision} (docs/design.md ACC-3, ACC-8, PAY-23):
 * the one place they are written. They are read by whoever stands at the door, so they are plain words,
 * and a refusal says nothing of who the person is. An allowed answer's first line is the person's first
 * name and the first letter of their last, worked out from the one text a name is kept as and cut to
 * fit; its second says to go ahead, or that the payment is overdue. Each line is at most
 * {@see LONGEST} characters. It decides nothing: it words what the decider answered.
 */
final readonly class AccessWords
{
    /** The most characters a line holds. */
    public const int LONGEST = 20;

    /** The second line of an answer that allows, with nothing more to say. */
    private const string GO_AHEAD = 'Go ahead';

    /** The first line of an answer that allows a person whose name holds no word. */
    private const string NO_NAME = 'Welcome';

    /**
     * The two lines of an answer.
     *
     * @param  AccessAnswer  $answer  The decider's answer.
     * @param  string  $name  The name of the person it is about, as kept; read only when it allows.
     */
    public static function of(AccessAnswer $answer, string $name): AccessLines
    {
        if (! $answer->allowed) {
            return self::refusal($answer->reason());
        }

        return new AccessLines(self::shortName($name), match ($answer->notice) {
            AccessNotice::PaymentOverdue => 'Payment overdue',
            null => self::GO_AHEAD,
        });
    }

    /**
     * The two lines of a refusal, by its reason.
     *
     * @param  AccessReason  $reason  The reason a reader shows.
     *
     * @throws \LogicException For the empty reason, which no refusal has.
     */
    public static function refusal(AccessReason $reason): AccessLines
    {
        return match ($reason) {
            AccessReason::CredentialUnknown => new AccessLines('Code not known', 'Ask for a new one'),
            AccessReason::Suspended => new AccessLines('Access suspended', 'Ask an admin'),
            AccessReason::NoMembership => new AccessLines('No membership', 'Join to use this'),
            AccessReason::MembershipPending => new AccessLines('Not a member yet', 'Finish joining'),
            AccessReason::MembershipLapsed => new AccessLines('Dues not paid', 'Pay to use this'),
            AccessReason::MembershipPaused => new AccessLines('Membership paused', 'Resume to use this'),
            AccessReason::KeyInDemonstration => new AccessLines('Demonstration only', 'Nobody is let in'),
            AccessReason::None => throw new \LogicException('A refusal always has a reason.'),
        };
    }

    /**
     * A name as a reader shows it: the first word and the first letter of the last, `Sam R.`, or the one
     * word of a name of one word, the first word cut so the whole fits a line.
     *
     * @param  string  $name  The name as kept, one text.
     */
    public static function shortName(string $name): string
    {
        $words = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY);
        if ($words === false || $words === []) {
            return self::NO_NAME;
        }
        $first = $words[0];
        $last = count($words) > 1 ? $words[count($words) - 1] : null;
        $initial = $last === null ? '' : ' '.mb_substr($last, 0, 1).'.';

        return mb_substr($first, 0, self::LONGEST - mb_strlen($initial)).$initial;
    }
}
