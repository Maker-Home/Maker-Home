<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Ledger;

use App\Contracts\People\PersonRecords;
use App\Contracts\PermissionAnswer;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Requests\Ledger\ListPaymentsRequest;
use App\Http\Resources\Ledger\LedgerPayment;
use App\Models\Ledger\Payment;
use App\Services\Ledger\LedgerReader;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List payments (docs/design.md ADM-1, PAY-5): every payment, or one payer's, the newest first. Every
 * field of a payment is of the visibility class `money`, so the list is refused to a caller who may not
 * see that class for everyone, naming the permission that would show it, and the refusal is counted as a
 * security event once the operation's transaction has ended (SEC-10, SEC-28, API-5). A payer not on file
 * keeps every payment out.
 */
final readonly class ListPayments
{
    /**
     * @param  LedgerReader  $reader  The ledger.
     * @param  PersonRecords  $people  The payer asked for.
     * @param  PermissionAnswer  $permissions  Whether the caller may see the money class for everyone.
     * @param  RefusedPermissions  $refusals  Counts a refusal as a security event.
     * @param  AfterTransactions  $after  Waits for the operation's transaction to end.
     */
    public function __construct(
        private LedgerReader $reader,
        private PersonRecords $people,
        private PermissionAnswer $permissions,
        private RefusedPermissions $refusals,
        private AfterTransactions $after,
    ) {}

    /**
     * One page of the payments.
     *
     * @param  ListPaymentsRequest  $request  The payer and the page.
     * @return Page<LedgerPayment>|Refusal A refusal with code `permissionMissing` for a caller who may not
     *                                     see the money of every account, `secondFactorNeeded` where only
     *                                     their roles would let them and those powers are not live, or
     *                                     `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListPaymentsRequest $request): Page|Refusal
    {
        $caller = Caller::of($request);
        $everyone = $this->permissions->holdsForEveryRecord($caller, VisibilityClass::Money->seenWith());
        if ($everyone !== true) {
            $this->after->run(function () use ($caller): void {
                $this->refusals->refusedPermission($caller->logName());
            });

            return $everyone;
        }
        $payer = null;
        $personId = $request->personId();
        if ($personId !== null) {
            $payer = $this->people->find($personId);
            if ($payer === null) {
                return new Page([], null);
            }
        }
        $page = $this->reader->payments($payer, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page(array_map(fn (Payment $payment): LedgerPayment => LedgerPayment::of($this->reader->paymentView($payment), $this->reader->personId($payment->recorded_by_person_id)), $page->items), $page->nextCursor);
    }
}
