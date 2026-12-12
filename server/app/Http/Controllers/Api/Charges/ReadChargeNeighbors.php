<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Charges;

use App\Http\Requests\Charges\ReadChargeNeighborsRequest;
use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Http\Resources\Reference;
use App\Models\Payments\Charge;
use App\Services\Ledger\PayerListVisibility;
use App\Services\Payments\ChargeList;
use App\Services\Payments\PaymentsReader;
use App\Support\Api\Caller;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Memberships\Money;
use App\Support\Payments\ChargeView;
use App\Support\Refusal;

/**
 * Read where a charge stands in the list of charges (docs/design.md ADM-1, PAY-16): the charges before and
 * after it under the list's own filters, the newest first, its place and the total, so that a charge's page
 * can step through the list it was opened from, the stuck charges among them. Each neighbor is named by what
 * the list's row shows of it: its payer's name and its amount, as `<their name>, $25.00`, or its amount alone for a
 * charge whose payer is not on record yet. The list is worked out afresh and nothing is kept.
 *
 * It is read as the list is, from the one query both call ({@see ChargeList::neighbors()}): under the list's
 * permission, and only to a caller the list is given, who sees the money and the name of every payer
 * ({@see PayerListVisibility}); any other is refused in the list's words and counted as the list counts it. A
 * charge whose payer the caller may not be given is refused before anything of the list is read, as reading
 * the charge refuses it and as an id that names nothing is (R129). A charge the filters do not keep now holds
 * its place.
 */
final readonly class ReadChargeNeighbors
{
    /**
     * @param  ChargeList  $charges  The list.
     * @param  PaymentsReader  $reader  A charge as the list's row reads it.
     * @param  PayerListVisibility  $visibility  Whether the caller may be given every payer's charges.
     */
    public function __construct(
        private ChargeList $charges,
        private PaymentsReader $reader,
        private PayerListVisibility $visibility,
    ) {}

    /**
     * The charge's place.
     *
     * @param  ReadChargeNeighborsRequest  $request  The list's filters.
     * @param  Charge  $chargeId  The charge the path named.
     * @return ListNeighbors|Refusal A refusal with code `permissionMissing` for a caller who may not see the
     *                               money and the name of every payer, or `secondFactorNeeded` where only
     *                               their roles would let them and those powers are not live.
     */
    public function __invoke(ReadChargeNeighborsRequest $request, Charge $chargeId): ListNeighbors|Refusal
    {
        $refused = $this->visibility->refusal(Caller::of($request));
        if ($refused !== null) {
            return $refused;
        }
        $neighbors = $this->charges->neighbors($request->states(), $request->stuck(), $chargeId);
        $names = [];
        foreach ($this->reader->chargeViews(array_values(array_filter([$neighbors->previous, $neighbors->next], static fn (?Charge $charge): bool => $charge !== null))) as $view) {
            $names[$view->charge->id] = self::name($view);
        }

        return ListNeighbors::of($neighbors->map(static fn (Charge $charge): ListNeighbor => new ListNeighbor($charge->publicId(), $names[$charge->id])));
    }

    /**
     * What the list's row shows of a charge, in a few words: its payer's name and its amount, or its amount
     * alone where no payer is on record yet.
     *
     * @param  ChargeView  $view  The charge as the row reads it.
     */
    private static function name(ChargeView $view): string
    {
        $amount = LedgerAmounts::words(new Money($view->charge->amount, $view->charge->currency));

        return $view->payer === null ? $amount : Reference::of($view->payer)->name.', '.$amount;
    }
}
