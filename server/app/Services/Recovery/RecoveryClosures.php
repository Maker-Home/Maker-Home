<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Contracts\NamedLock;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Recovery\RecoveryCase;
use App\Models\Recovery\RecoveryClosure;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\ActedBy;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * An admin's closing of a case, with a reason (docs/design.md PAY-22): the one writer of a closing, the one
 * fact of where a case stands that is stored. A case closed has ended: no step is sent, nothing retries it
 * and its link no longer works. What it still owes stays owed on the ledger. The closing announces
 * `recoveryCase.closed` in the same transaction. Whether the caller may close a case is the admins' work
 * on cases to ask before this is called.
 */
final readonly class RecoveryClosures
{
    /** How long a closing waits for another change of the same case, in seconds. */
    private const float LOCK_WAIT_SECONDS = 5.0;

    /**
     * @param  ConnectionResolverInterface  $connections  The caller's transaction. Its default connection is asked at each call.
     * @param  NamedLock  $locks  The case's lock.
     * @param  RecoveryReader  $reader  Where the case stands.
     * @param  RecoveryMoments  $moments  Announces it over.
     * @param  ClockInterface  $clock  When.
     * @param  LoggerInterface  $log  The log.
     * @param  KeyColumns  $keyColumns  Writes who closed it.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private NamedLock $locks,
        private RecoveryReader $reader,
        private RecoveryMoments $moments,
        private ClockInterface $clock,
        private LoggerInterface $log,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Close a case, inside the caller's transaction; a case closed already answers its closing.
     *
     * @param  RecoveryCase  $case  The case.
     * @param  ActedBy  $by  Who closes it: an admin, or an integration key.
     * @param  string  $reason  Why, in the admin's words.
     * @return RecoveryClosure|Refusal A refusal with code `caseNotOpen` for a case recovered, or ended
     *                                 because what it was for ended.
     *
     * @throws \LogicException Outside a transaction.
     */
    public function close(RecoveryCase $case, ActedBy $by, string $reason): RecoveryClosure|Refusal
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('A case is closed inside a transaction.');
        }
        if (! $this->locks->acquireForTransaction(RecoveryHolds::caseLock($case->id), self::LOCK_WAIT_SECONDS)) {
            throw new \RuntimeException('Another change of this case took too long.');
        }
        $closed = $this->reader->closureOf($case);
        if ($closed !== null) {
            return $closed;
        }
        if (! $this->reader->standing($case)->isOpen()) {
            return new Refusal(RefusalCode::CaseNotOpen, 'This payment problem is no longer open, so it is not closed.', 'The case is recovered or ended.');
        }
        $closure = new RecoveryClosure(['recovery_case_id' => $case->id, ...$this->keyColumns->columns($by, 'recovery_closures', 'closed'), 'reason' => $reason, 'closed_at' => $this->clock->now()]);
        $closure->save();
        $this->moments->announceOver($case);
        $this->log->info('Recovery case closed', ['recoveryCaseId' => $case->public_id]);

        return $closure;
    }
}
