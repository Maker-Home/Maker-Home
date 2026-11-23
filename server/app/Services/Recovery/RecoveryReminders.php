<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Contracts\Notifications\Notifier;
use App\Enums\Catalogue\RefusalCode;
use App\Jobs\Recovery\SendRecoveryCaseReminder;
use App\Models\Recovery\RecoveryCase;
use App\Support\Notifications\MessageNotYetSent;
use App\Support\Refusal;
use Illuminate\Contracts\Bus\Dispatcher;
use Psr\Log\LoggerInterface;

/**
 * A reminder an admin sends about a case of a failed payment (docs/design.md PAY-26, PAY-35): the payment
 * problem notice again, to the payer, with a new link to the case, through the notifier, with no words of
 * the admin's own. It is pushed as a job in the transaction that orders it and sent outside it, under the
 * reminder's own origin, so a job run twice sends once; and it asks as it is sent whether the case is
 * still followed up, so a case paid meanwhile, or held, is told nothing.
 */
final readonly class RecoveryReminders
{
    /** Where a reminder comes from, before its own id. */
    public const string ORIGIN = RecoveryNotices::PAYMENT_PROBLEM.'.reminder.';

    /**
     * @param  RecoveryReader  $reader  Whether the case is followed up.
     * @param  RecoveryHolds  $holds  The case's lock.
     * @param  RecoveryTargets  $targets  The payer, with a new link.
     * @param  Notifier  $notifier  Sends it.
     * @param  Dispatcher  $jobs  Pushes the job.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private RecoveryReader $reader,
        private RecoveryHolds $holds,
        private RecoveryTargets $targets,
        private Notifier $notifier,
        private Dispatcher $jobs,
        private LoggerInterface $log,
    ) {}

    /**
     * Order a reminder about a case, inside the caller's transaction, under the case's lock.
     *
     * @param  RecoveryCase  $case  The case.
     * @param  string  $reminderId  The reminder's own id, which its origin carries.
     * @return true|Refusal A refusal with code `caseNotOpen` for a case recovered or ended, or held: a held
     *                      case is released before a reminder is sent.
     *
     * @throws \LogicException Outside a transaction.
     */
    public function order(RecoveryCase $case, string $reminderId): true|Refusal
    {
        $this->holds->lock($case);
        if (! $this->reader->standing($case)->isOpen()) {
            return new Refusal(RefusalCode::CaseNotOpen, 'This payment problem is no longer open, so no reminder is sent.', 'The case is recovered or ended.');
        }
        if ($this->reader->liveHoldOf($case) !== null) {
            return new Refusal(RefusalCode::CaseNotOpen, 'This payment problem is on hold, so no reminder is sent. Release the hold first.', 'The case is held; a reminder is sent only once it is released.');
        }
        $this->jobs->dispatch(new SendRecoveryCaseReminder($case->public_id, $reminderId));
        $this->log->info('A reminder about a recovery case is to be sent', ['recoveryCaseId' => $case->public_id, 'reminderId' => $reminderId]);

        return true;
    }

    /**
     * Send a reminder, once, with a new link, while its case is followed up, to each of the payer's
     * addresses (NTF-9). Outside any transaction.
     *
     * @param  string  $caseId  The case's public id.
     * @param  string  $reminderId  The reminder's own id.
     * @return bool Whether it was handed to the notifier: false for a case gone, no longer open or held, or whose link is refused.
     *
     * @throws MessageNotYetSent When a transport could not take a message to one of the payer's addresses
     *                           now; the others are sent all the same.
     */
    public function send(string $caseId, string $reminderId): bool
    {
        $case = $this->reader->find($caseId);
        $targets = $case === null || ! $this->reader->isFollowedUp($case) ? [] : $this->targets->payerEverywhereWithLink($case);
        if ($targets === []) {
            $this->log->info('A reminder about a recovery case is not sent, the case no longer being followed up', ['recoveryCaseId' => $caseId, 'reminderId' => $reminderId]);

            return false;
        }
        $waiting = null;
        foreach ($targets as $target) {
            try {
                $this->notifier->send(RecoveryNotices::PAYMENT_PROBLEM, $target, self::ORIGIN.$reminderId);
            } catch (MessageNotYetSent $notYet) {
                $waiting ??= $notYet;
            }
        }
        if ($waiting !== null) {
            throw $waiting;
        }

        return true;
    }
}
