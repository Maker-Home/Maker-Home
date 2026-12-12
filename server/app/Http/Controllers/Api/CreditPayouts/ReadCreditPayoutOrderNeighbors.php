<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\CreditPayouts;

use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\Ledger\CreditPayoutOrder;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\PayerVisibility;
use App\Services\Permissions\RecordPermissions;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read where an order to pay credit out stands in the list of its payer's orders (docs/design.md ADM-1,
 * PAY-41): the orders before and after it in the list's own order, the newest first, its place and the
 * total, so that an order's page can step through the orders on the person's account. It stands under the
 * list's own path, beside it, and the list takes no filter, so the read takes no field.
 *
 * It is read as the list is, under its permission, from the one query both call
 * ({@see LedgerReader::payoutOrderNeighbors()}) with the one sight both ask ({@see PayerVisibility::forPayersList()}):
 * a person whose money and name the caller may not be given is refused, as the list refuses them and as an
 * id that names nobody is (R129). The order the path names is answered or refused exactly as reading it is,
 * and one of another person is refused as an id that names nothing is (SEC-10). Each neighbor is named by its
 * amount, which the list's row gives the same caller; every order of the list is the one payer's. The list is
 * worked out afresh and nothing is kept.
 */
final readonly class ReadCreditPayoutOrderNeighbors
{
    /**
     * @param  LedgerReader  $reader  The list.
     * @param  PayerVisibility  $visibility  Whether the caller may be given the person's money.
     * @param  RecordPermissions  $records  Refuses an order of another person as one that does not exist.
     */
    public function __construct(
        private LedgerReader $reader,
        private PayerVisibility $visibility,
        private RecordPermissions $records,
    ) {}

    /**
     * The order's place.
     *
     * @param  Request  $request  The call, which carries nothing.
     * @param  Person  $personId  The person the path names, whose list it is.
     * @param  CreditPayoutOrder  $creditPayoutOrderId  The order the path names.
     * @return ListNeighbors|Refusal A refusal with code `permissionMissing` for a person whose money the caller
     *                               may not be given, or for an order of another person, as for an id of none.
     */
    public function __invoke(Request $request, Person $personId, CreditPayoutOrder $creditPayoutOrderId): ListNeighbors|Refusal
    {
        $shown = $this->visibility->forPayersList($request, $personId);
        if ($shown !== true) {
            return $shown;
        }
        if ($creditPayoutOrderId->payer_person_id !== $personId->id) {
            return $this->records->asMissing($request, 'creditPayoutOrderId');
        }
        $neighbors = $this->reader->payoutOrderNeighbors($personId, $creditPayoutOrderId);

        return ListNeighbors::of($neighbors->map(static fn (CreditPayoutOrder $order): ListNeighbor => new ListNeighbor($order->publicId(), LedgerAmounts::words(new Money($order->amount, $order->currency)))));
    }
}
