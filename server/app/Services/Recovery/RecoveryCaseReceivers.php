<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Contracts\Notifications\SequenceReceivers;
use App\Models\Recovery\RecoveryCase;
use App\Support\Notifications\NotificationSequence;
use App\Support\Notifications\NotificationTarget;
use App\Support\PublicId;

/**
 * Who a step of a case's sequence tells (docs/design.md PAY-23, PAY-24, PAY-29, NTF-4, NTF-9): the case's
 * payer, at the address their messages go to and, by email, at the address they sign in with where that is
 * another; the come-back after a lapse, which is not about a payment due, where their messages go alone.
 * A sequence is about a case, or, once a hold of the case is released or has passed its day, about that
 * hold, which names the case. A step of a case that is not followed up now, recovered, ended or held, tells nobody, so its
 * sequence stops there. A step that carries the case's link has it made now, by the worker that sends the
 * step, as the one write this reader makes ({@see RecoveryTargets}); the come-back after a lapse carries
 * none, and leads to the portal.
 */
final readonly class RecoveryCaseReceivers implements SequenceReceivers
{
    /**
     * @param  RecoveryReader  $reader  The case, and whether it is followed up.
     * @param  RecoveryTargets  $targets  The payer, with the link.
     */
    public function __construct(
        private RecoveryReader $reader,
        private RecoveryTargets $targets,
    ) {}

    /**
     * The payer of the case the sequence is about, while its step should go.
     *
     * @param  NotificationSequence  $sequence  The sequence.
     * @param  PublicId  $subjectId  The case, or a released hold of it.
     * @return list<NotificationTarget>
     */
    #[\Override]
    public function getTargets(NotificationSequence $sequence, PublicId $subjectId): array
    {
        $case = $this->caseOf($subjectId);
        if ($case === null) {
            return [];
        }
        if ($sequence->key === RecoveryNotices::COME_BACK_SEQUENCE) {
            if (! $this->reader->awaitsComeBack($case)) {
                return [];
            }

            return [$this->targets->withoutLink($case, $this->reader->payerOf($case), ['address' => $this->targets->frontend()->to(RecoveryNotices::COME_BACK_PATH)])];
        }
        if (! RecoveryNotices::carriesLink($sequence->key) || ! $this->reader->isFollowedUp($case)) {
            return [];
        }

        return $this->targets->payerEverywhereWithLink($case);
    }

    /**
     * The case a sequence's subject names: the case itself, or the case of a hold that was released or has
     * passed its day.
     *
     * @param  PublicId  $subjectId  The subject.
     */
    private function caseOf(PublicId $subjectId): ?RecoveryCase
    {
        $case = $this->reader->find($subjectId->value);
        if ($case !== null) {
            return $case;
        }
        $hold = $this->reader->hold($subjectId->value);

        return $hold === null || ($hold->released_at === null && ! $this->reader->pastItsDay($hold)) ? null : $this->reader->caseOfHold($hold);
    }
}
