<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Payments;

use App\Contracts\People\PersonRepository;
use App\Http\Requests\Payments\ListPaymentsRequest;
use App\Http\Resources\Ledger\LedgerPayment;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\PayerListVisibility;
use App\Services\PaymentReports\PaymentResources;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List payments (docs/design.md ADM-1, PAY-5): every payment, or one payer's, the newest first. Every
 * field of a payment is of the visibility class `money`, and its payer is named whole, so the list is
 * refused to a caller who may not see the money of everyone or does not hold the permission to view people, naming the permission that would
 * show the first it lacks (R129), and the refusal is counted as a security event once the operation's
 * transaction has ended (SEC-10, SEC-28, API-5): the one answer {@see PayerListVisibility} gives it and a
 * payment's place in it alike. A payer not on file keeps every payment out.
 */
final readonly class ListPayments
{
    /**
     * @param  LedgerReader  $reader  The ledger.
     * @param  PersonRepository  $people  The payer asked for.
     * @param  PayerListVisibility  $visibility  Whether the caller may be given every payer's payments.
     * @param  PaymentResources  $resources  The payment as answered.
     */
    public function __construct(
        private LedgerReader $reader,
        private PersonRepository $people,
        private PayerListVisibility $visibility,
        private PaymentResources $resources,
    ) {}

    /**
     * One page of the payments.
     *
     * @param  ListPaymentsRequest  $request  The payer and the page.
     * @return Page<LedgerPayment>|Refusal A refusal with code `permissionMissing` for a caller who may not
     *                                     see the money of every payer or the permission to view people, `secondFactorNeeded` where only
     *                                     their roles would let them and those powers are not live, or
     *                                     `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListPaymentsRequest $request): Page|Refusal
    {
        $refused = $this->visibility->refusal(Caller::of($request));
        if ($refused !== null) {
            return $refused;
        }
        $payer = null;
        $personId = $request->personId();
        if ($personId !== null) {
            $payer = $this->people->find($personId);
            if ($payer === null) {
                return Page::empty($request->page());
            }
        }
        $page = $this->reader->payments($payer, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return $page->withItems($this->resources->rows($page->items));
    }
}
