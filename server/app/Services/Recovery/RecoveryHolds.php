<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Contracts\NamedLock;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Recovery\RecoveryCase;
use App\Models\Recovery\RecoveryHold;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Notifications\Sequences;
use App\Support\ActedBy;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * An admin's hold of a case's sequence, for a hardship or for a promise to pay by a day, and its release
 * (docs/design.md PAY-26): the one writer of a hold. While a hold is in force, no step of its case's
 * sequence is sent, since every step asks first whether the case is followed up, and the schedule does not
 * retry it; a method the member saves still retries it (PAY-9). A step that came due while the case was
 * held stopped its sequence, so a release starts the case's sequence again from its first step, counted
 * from the release, as a sequence of the hold's own; the daily job starts it the same way, once, when the
 * day of a hold passes ({@see RecoveryMoments}). A hold set again replaces the one in force and starts no
 * sequence. The operations an admin calls are the admins' work on cases; whether the caller may hold a
 * case is theirs to ask before this is called.
 */
final readonly class RecoveryHolds
{
    /** How long a hold waits for another change of the same case, in seconds. */
    private const float LOCK_WAIT_SECONDS = 5.0;

    /**
     * @param  ConnectionResolverInterface  $connections  The caller's transaction. Its default connection is asked at each call.
     * @param  NamedLock  $locks  The case's lock.
     * @param  RecoveryReader  $reader  Where the case stands, and its hold.
     * @param  Sequences  $sequences  Starts the sequence again on a release.
     * @param  ClockInterface  $clock  When.
     * @param  LoggerInterface  $log  The log.
     * @param  KeyColumns  $keyColumns  Writes who did it, the integration key's column once it is there.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private NamedLock $locks,
        private RecoveryReader $reader,
        private Sequences $sequences,
        private ClockInterface $clock,
        private LoggerInterface $log,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * The name of a case's lock, which a hold, a release, a reminder and a closing take.
     *
     * @param  int  $caseKey  The case's row key.
     */
    public static function caseLock(int $caseKey): string
    {
        return 'recovery.case.'.$caseKey;
    }

    /**
     * Hold a case's sequence, inside the caller's transaction. A hold in force with the same reason and day
     * is answered as it is; any other hold not yet released is released in its place, and no sequence
     * starts for it.
     *
     * @param  RecoveryCase  $case  The case.
     * @param  ActedBy  $admin  Who holds it: an admin, or an integration key.
     * @param  string  $reason  Why, in the admin's words.
     * @param  ?string  $expectedPaymentOn  The day the payer promised to pay by, `Y-m-d`, today or later; null for a hold with no day.
     * @return RecoveryHold|Refusal A refusal with code `caseNotOpen` for a case recovered or ended.
     *
     * @throws \LogicException Outside a transaction.
     */
    public function hold(RecoveryCase $case, ActedBy $admin, string $reason, ?string $expectedPaymentOn = null): RecoveryHold|Refusal
    {
        $this->lock($case);
        if (! $this->reader->standing($case)->isOpen()) {
            return new Refusal(RefusalCode::CaseNotOpen, 'This payment problem is no longer open, so it is not held.', 'The case is recovered or ended.');
        }
        $standing = $this->reader->unreleasedHoldOf($case);
        if ($standing !== null) {
            if ($this->reader->inForce($standing) !== null && $standing->reason === $reason && $standing->expected_payment_on === $expectedPaymentOn) {
                return $standing;
            }
            $standing->fill([...$this->keyColumns->columns($admin, 'recovery_holds', 'released'), 'released_at' => $this->clock->now()]);
            $standing->save();
            $this->log->info('Recovery case hold replaced', ['recoveryCaseId' => $case->public_id, 'recoveryHoldId' => $standing->public_id]);
        }
        $hold = new RecoveryHold(['recovery_case_id' => $case->id, ...$this->keyColumns->columns($admin, 'recovery_holds', 'held'), 'reason' => $reason, 'expected_payment_on' => $expectedPaymentOn, 'held_at' => $this->clock->now(), ...$this->keyColumns->columns(ActedBy::system(), 'recovery_holds', 'released'), 'released_at' => null]);
        $hold->save();
        $this->log->info('Recovery case held', ['recoveryCaseId' => $case->public_id, 'recoveryHoldId' => $hold->public_id]);

        return $hold;
    }

    /**
     * Release a case's hold, inside the caller's transaction, and start the case's sequence again; a case
     * with no hold not yet released is answered as it is.
     *
     * @param  RecoveryCase  $case  The case.
     * @param  ActedBy  $admin  Who releases it: an admin, or an integration key.
     * @return RecoveryHold|Refusal|null The hold released now; null where there was none. A refusal with
     *                                   code `caseNotOpen` for a case recovered or ended.
     *
     * @throws \LogicException Outside a transaction.
     */
    public function release(RecoveryCase $case, ActedBy $admin): RecoveryHold|Refusal|null
    {
        $this->lock($case);
        if (! $this->reader->standing($case)->isOpen()) {
            return new Refusal(RefusalCode::CaseNotOpen, 'This payment problem is no longer open, so it has no hold to release.', 'The case is recovered or ended.');
        }
        $hold = $this->reader->unreleasedHoldOf($case);
        if ($hold === null) {
            return null;
        }
        $hold->fill([...$this->keyColumns->columns($admin, 'recovery_holds', 'released'), 'released_at' => $this->clock->now()]);
        $hold->save();
        $this->sequences->start(RecoveryNotices::sequenceOf($case->type, $case->cause), $hold->publicId());
        $this->log->info('Recovery case released', ['recoveryCaseId' => $case->public_id, 'recoveryHoldId' => $hold->public_id]);

        return $hold;
    }

    /**
     * Start a case's sequence again where its hold has passed its day, inside the caller's transaction:
     * once, since a sequence of the hold's own is started only once.
     *
     * @param  RecoveryCase  $case  The case, open.
     * @return bool Whether it was started now.
     *
     * @throws \LogicException Outside a transaction.
     */
    public function resumePastDay(RecoveryCase $case): bool
    {
        $this->lock($case);
        $hold = $this->reader->unreleasedHoldOf($case);
        if ($hold === null || ! $this->reader->pastItsDay($hold) || ! $this->reader->standing($case)->isOpen()) {
            return false;
        }
        $started = $this->sequences->start(RecoveryNotices::sequenceOf($case->type, $case->cause), $hold->publicId());
        if ($started) {
            $this->log->info('A recovery case\'s hold passed its day, and its messages start again', ['recoveryCaseId' => $case->public_id, 'recoveryHoldId' => $hold->public_id]);
        }

        return $started;
    }

    /**
     * Take the case's lock for the caller's transaction.
     *
     * @param  RecoveryCase  $case  The case.
     *
     * @throws \LogicException Outside a transaction.
     */
    public function lock(RecoveryCase $case): void
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('A case is changed inside a transaction.');
        }
        if (! $this->locks->acquireForTransaction(self::caseLock($case->id), self::LOCK_WAIT_SECONDS)) {
            throw new \RuntimeException('Another change of this case took too long.');
        }
    }
}
