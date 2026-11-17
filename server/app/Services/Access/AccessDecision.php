<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Contracts\Memberships\MembershipStandings;
use App\Enums\Access\AccessNotice;
use App\Enums\Access\AccessReason;
use App\Enums\Memberships\Standing;
use App\Support\Access\AccessAnswer;
use App\Support\Access\AccessQuestion;

/**
 * The one decider of access (docs/design.md ACC-1, ACC-2, P5): whether a person may come in at a moment,
 * with every reason it finds, in the order of ACC-2's steps. Nothing else decides: not the check that
 * asks it, not the words a reader shows, not the record of a check. It reads and never writes.
 *
 * It takes these steps of ACC-2 now. Step 1: a credential that resolved to nobody on record is refused as
 * unknown, and one that is the person's and does not work now is refused for its own reason: a badge's
 * code too old or too far ahead, used already, or from a phone whose enrollment was revoked (ACC-5). Step 2: a suspended person is refused. Then a place that is out of service refuses everyone
 * (ACC-12); nobody passes a mark yet, since who may maintain a tool comes with certifications. Step 4, of its reasons only a membership: standing at
 * the moment, worked out by {@see MembershipStandings::personAt()} alone, where good standing allows,
 * grace allows and says the payment is overdue (MEM-6, PAY-23), pending and lapsed each refuse with
 * their own reason, and none or an ended membership refuses as no membership. A suspension is read
 * through the same standing, which answers suspended whatever covers the person, so a suspended person's
 * one reason is the suspension. An admin role lets nobody in yet. The moment may be past or to come, and
 * is answered from what held on its day.
 *
 * Each later step of ACC-2 is one more step of this class, taken in its place in the order: never a
 * second path.
 */
final readonly class AccessDecision
{
    /**
     * @param  MembershipStandings  $standings  Where a person stands at a moment.
     */
    public function __construct(private MembershipStandings $standings) {}

    /**
     * Decide.
     *
     * @param  AccessQuestion  $question  Who, when, and whether the place is in service.
     */
    public function decide(AccessQuestion $question): AccessAnswer
    {
        if ($question->person === null) {
            return AccessAnswer::refused(AccessReason::CredentialUnknown);
        }
        if ($question->credentialRefusal !== null) {
            return AccessAnswer::refused($question->credentialRefusal);
        }
        $standing = $this->standings->personAt($question->person, $question->at)->standing;
        if ($standing === Standing::Suspended) {
            return AccessAnswer::refused(AccessReason::Suspended);
        }
        if (! $question->inService) {
            return AccessAnswer::refused(AccessReason::OutOfService);
        }

        return match ($standing) {
            Standing::Good => AccessAnswer::allowed(),
            Standing::Grace => AccessAnswer::allowed(AccessNotice::PaymentOverdue),
            Standing::Pending => AccessAnswer::refused(AccessReason::MembershipPending),
            Standing::Lapsed => AccessAnswer::refused(AccessReason::MembershipLapsed),
            Standing::Ended, null => AccessAnswer::refused(AccessReason::NoMembership),
        };
    }
}
