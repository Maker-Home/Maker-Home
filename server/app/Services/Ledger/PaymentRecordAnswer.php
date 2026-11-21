<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Contracts\PathRecordAnswer;
use App\Http\Controllers\Api\Ledger\ReadPayment;
use App\Http\Resources\Ledger\LedgerPayment;
use App\Models\Ledger\Payment;
use App\Services\PaymentReports\PaymentAnswers;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;

/**
 * A payment as its read gives it, built again under its payer's ledger lock, for the check of a write's
 * `If-Match` (docs/design.md API-26, PAY-5, PAY-24): every row of a payer's ledger, a release of a payment's
 * credit and a refund among them, is written under that lock, the ledger's second step of its one order
 * ({@see Ledger}), which the check takes alone and first, so a writer then takes its payer's row and the rest in
 * that order. Then what {@see ReadPayment} answers. Nothing to a caller without the permission the read declares
 * ({@see ReadPermission}).
 */
final readonly class PaymentRecordAnswer implements PathRecordAnswer
{
    /** The path parameter that names a payment. */
    public const string PARAMETER = 'paymentId';

    /**
     * @param  Ledger  $ledger  The payer's ledger lock.
     * @param  PaymentAnswers  $answers  The read's answer.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the read declares.
     */
    public function __construct(
        private Ledger $ledger,
        private PaymentAnswers $answers,
        private ReadPermission $reads,
    ) {}

    /**
     * Take the payer's ledger lock, and answer the payment as its read would.
     *
     * @param  ResolvedPath  $path  The path's records, the payment among them.
     * @param  Caller  $caller  Who is calling.
     *
     * @throws \RuntimeException When another write of the payer's ledger holds the lock past the wait.
     */
    #[\Override]
    public function lockAndAnswer(ResolvedPath $path, Caller $caller): ?LedgerPayment
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof Payment || ! $this->reads->holdsFor($caller, ReadPayment::class, $named)) {
            return null;
        }
        $this->ledger->lockLedgersOf([], [$named->payer_person_id]);

        return $this->answers->read($named);
    }
}
