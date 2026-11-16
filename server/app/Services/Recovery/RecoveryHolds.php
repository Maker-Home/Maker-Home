<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Contracts\NamedLock;
use App\Enums\Catalogue\RefusalCode;
use App\Models\People\Person;
use App\Models\Recovery\RecoveryCase;
use App\Models\Recovery\RecoveryHold;
use App\Services\Notifications\Sequences;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * An admin's hold of a case's sequence for a hardship, and its release (docs/design.md PAY-26): the one
 * writer of a hold. While a case is held, no step of its sequence is sent, since every step asks first
 * whether the case is followed up, and the schedule does not retry it; a method the member saves still
 * retries it (PAY-9). A step that came due while the case was held stopped its sequence, so a release
 * starts the case's sequence again from its first step, counted from the release, as a sequence of the
 * hold's own. The operations an admin calls are the admins' work on cases; whether the caller may hold a
 * case is theirs to ask before this is called.
 */
final readonly class RecoveryHolds
{
    /** How long a hold waits for another change of the same case, in seconds. */
    private const float LOCK_WAIT_SECONDS = 5.0;

    /**
     * @param  ConnectionInterface  $database  The caller's transaction.
     * @param  NamedLock  $locks  The case's lock.
     * @param  RecoveryReader  $reader  Where the case stands, and its live hold.
     * @param  Sequences  $sequences  Starts the sequence again on a release.
     * @param  ClockInterface  $clock  When.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionInterface $database,
        private NamedLock $locks,
        private RecoveryReader $reader,
        private Sequences $sequences,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * The name of a case's lock, which a hold, a release and a closing take.
     *
     * @param  int  $caseKey  The case's row key.
     */
    public static function caseLock(int $caseKey): string
    {
        return 'recovery.case.'.$caseKey;
    }

    /**
     * Hold a case's sequence, inside the caller's transaction; a case held already answers its hold.
     *
     * @param  RecoveryCase  $case  The case.
     * @param  Person  $admin  Who holds it.
     * @param  string  $reason  Why, in the admin's words.
     * @return RecoveryHold|Refusal A refusal with code `caseNotOpen` for a case recovered or ended.
     *
     * @throws \LogicException Outside a transaction.
     */
    public function hold(RecoveryCase $case, Person $admin, string $reason): RecoveryHold|Refusal
    {
        $this->lock($case);
        $live = $this->reader->liveHoldOf($case);
        if ($live !== null) {
            return $live;
        }
        if (! $this->reader->standing($case)->isOpen()) {
            return new Refusal(RefusalCode::CaseNotOpen, 'This payment problem is no longer open, so it is not held.', 'The case is recovered or ended.');
        }
        $hold = new RecoveryHold(['recovery_case_id' => $case->id, 'held_by_person_id' => $admin->id, 'reason' => $reason, 'held_at' => $this->clock->now(), 'released_by_person_id' => null, 'released_at' => null]);
        $hold->save();
        $this->log->info('Recovery case held', ['recoveryCaseId' => $case->public_id, 'recoveryHoldId' => $hold->public_id]);

        return $hold;
    }

    /**
     * Release a hold, inside the caller's transaction, and start the case's sequence again where the case
     * is still open; a hold released already answers itself.
     *
     * @param  RecoveryHold  $hold  The hold.
     * @param  Person  $admin  Who releases it.
     *
     * @throws \LogicException Outside a transaction.
     */
    public function release(RecoveryHold $hold, Person $admin): RecoveryHold
    {
        $case = $this->reader->caseOfHold($hold);
        $this->lock($case);
        $hold->refresh();
        if ($hold->released_at !== null) {
            return $hold;
        }
        $hold->fill(['released_by_person_id' => $admin->id, 'released_at' => $this->clock->now()]);
        $hold->save();
        if ($this->reader->standing($case)->isOpen()) {
            $this->sequences->start(RecoveryNotices::sequenceOf($case->type), $hold->publicId());
        }
        $this->log->info('Recovery case released', ['recoveryCaseId' => $case->public_id, 'recoveryHoldId' => $hold->public_id]);

        return $hold;
    }

    /**
     * Take the case's lock for the caller's transaction.
     *
     * @param  RecoveryCase  $case  The case.
     *
     * @throws \LogicException Outside a transaction.
     */
    private function lock(RecoveryCase $case): void
    {
        if ($this->database->transactionLevel() === 0) {
            throw new \LogicException('A hold is changed inside a transaction.');
        }
        if (! $this->locks->takeForTransaction(self::caseLock($case->id), self::LOCK_WAIT_SECONDS)) {
            throw new \RuntimeException('Another change of this case took too long.');
        }
    }
}
