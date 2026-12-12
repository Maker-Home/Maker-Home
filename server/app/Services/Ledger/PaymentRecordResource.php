<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\Payments\ReadPayment;
use App\Http\Controllers\Api\Payments\ReleasePaymentCredit;
use App\Http\Controllers\Api\Payments\SetPaymentProviderReference;
use App\Http\Resources\Ledger\LedgerPayment;
use App\Models\Ledger\Payment;
use App\Services\PaymentReports\PaymentResources;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;

/**
 * A payment as its read gives it, built again under its payer's ledger lock, for the check of a write's
 * `If-Match` (docs/design.md API-26, PAY-5, PAY-24): every row of a payer's ledger, a release of a payment's
 * credit and a refund among them, is written under that lock, the ledger's second step of its one order
 * ({@see Ledger}), which the check takes alone and first, so a writer then takes its payer's row and the rest in
 * that order. Then what {@see ReadPayment} answers. Nothing to a caller without the permission the read declares
 * ({@see ReadPermission}).
 *
 * Giving the payment company's own id for a payment's charge ({@see SetPaymentProviderReference}) asks the
 * company about the charge before it takes the payer's ledger lock, so that no other write of the payer's money
 * waits on the company's answer (PAY-50). Where the request's route is that write, the check takes no ledger
 * lock: it locks the payment's own row (`for no key update`, which a row of another table that points at it
 * does not wait on), which no other write of the payer's ledger takes, so a second giving of the id waits for
 * the first and is then compared with what the first left.
 */
final readonly class PaymentRecordResource implements PathRecordResource
{
    /** The path parameter that names a payment. */
    public const string PARAMETER = 'paymentId';

    /**
     * @param  Ledger  $ledger  The payer's ledger lock.
     * @param  PaymentResources  $resources  The read's answer.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the read declares.
     * @param  Request  $request  The write's request, whose route says whether it gives the company's id.
     */
    public function __construct(
        private Ledger $ledger,
        private PaymentResources $resources,
        private ReadPermission $reads,
        private Request $request,
    ) {}

    /**
     * Take the payer's ledger lock, or the payment's own row for giving the company's id, and answer the
     * payment as its read would. For a release of its credit the payer's payment-methods lock is taken
     * first, as the release takes it.
     *
     * @param  ResolvedPath  $path  The path's records, the payment among them.
     * @param  Caller  $caller  Who is calling.
     *
     * @throws \RuntimeException When another write of the payer's ledger holds the lock past the wait.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?LedgerPayment
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof Payment || ! $this->reads->isGrantedFor($caller, ReadPayment::class, $named)) {
            return null;
        }
        $route = $this->request->route();
        if ($route instanceof Route && $route->getControllerClass() === SetPaymentProviderReference::class) {
            $locked = Payment::query()->whereKey($named->id)->lock('for no key update')->first();

            return $locked instanceof Payment ? $this->resources->read($locked) : null;
        }
        if ($route instanceof Route && $route->getControllerClass() === ReleasePaymentCredit::class) {
            // The release spends the credit on lines a charge may be ordered for, so it takes the payer's
            // payment-methods lock before their ledger lock, the one order ({@see Ledger::releaseCredit()}).
            $this->ledger->lockToCharge($named->payer_person_id);
        }
        $this->ledger->lockLedgersOf([], [$named->payer_person_id]);

        return $this->resources->read($named);
    }
}
