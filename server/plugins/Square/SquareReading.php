<?php

declare(strict_types=1);

namespace Plugins\Square;

use App\Contracts\Capabilities\PaymentOutsidePage;
use App\Contracts\Capabilities\PaymentOutsidePayment;
use App\Contracts\Capabilities\PaymentPeriodRequest;
use App\Contracts\Capabilities\PaymentSettlement;
use App\Contracts\Capabilities\PaymentSettlementPage;
use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\PluginNonsense;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Integrations\PaymentFields;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Square\Core\Pagination\Page;
use Square\Core\Pagination\Pager;
use Square\Customers\Requests\BulkRetrieveCustomersRequest;
use Square\Exceptions\SquareApiException;
use Square\Orders\Requests\BatchGetOrdersRequest;
use Square\Payments\Requests\ListPaymentsRequest;
use Square\Payouts\Requests\ListEntriesPayoutsRequest;
use Square\Payouts\Requests\ListPayoutsRequest;
use Square\Refunds\Requests\GetRefundsRequest;
use Square\SquareClient;
use Square\Types\BatchGetOrdersResponse;
use Square\Types\BulkRetrieveCustomersResponse;
use Square\Types\GetPaymentRefundResponse;
use Square\Types\ListLocationsResponse;
use Square\Types\ListPaymentsResponse;
use Square\Types\ListPayoutsResponse;
use Square\Types\Order;
use Square\Types\Payment as SquarePayment;
use Square\Types\Payout;
use Square\Types\PayoutEntry;

/**
 * What Square reports over a period, read for the core (docs/design.md PAY-51, PAY-61, PAY-62, SEC-45),
 * through its Payouts, Payments, Orders, Customers and Locations APIs, each call made through Square's
 * SDK ({@see SquareSdk}) by its request types and read from its typed answers. It only reads.
 *
 * Payouts are read for every location the settings name, the payments location first. A payout is read
 * with its entries: what its charges came to is the charges' gross, what it took back the refunds' and
 * the disputes' gross, the fees the entries' fees with the entries that are themselves a fee (a deposit's
 * fee, a fee, the tax on a fee, a third party's fee) and any fee Square took from the payout itself, any
 * other entry an adjustment, and what it paid out the payout's own amount, which is below nothing where
 * it took more back than it carried. A payout Square says is paid is reported and one that failed is not;
 * a page that holds one still on its way is refused, so the core reads the period again once it is paid.
 *
 * The payments taken outside are those Square completed at each location the settings name for the
 * register, read twice over for each location: those made in the period, and then those changed in it
 * that were made before it, such as a sale given back later or one that completed late, each as it now
 * stands. Each carries the tax its order collected where it has an order, shared among the order's
 * payments by their amounts when it was paid in parts, what was given back of it and of its tax, the name
 * of its location, and its customer, with the customer's email address where the buyer gave none at the
 * register and Square knows one. A payment this plugin's own application made carries the system's
 * reference where it is of the system's form, so the core reads it in only once; one whose reference
 * Square kept only as its digest is left out, since it is the system's own and cannot be marked so; any
 * other payment of the application is read in with no reference.
 *
 * A cursor it hands back is the place it reached, a colon and Square's own cursor there as Square gave
 * it; one it did not give is refused, and one Square no longer takes, since Square's live minutes, is
 * answered as unavailable, so the core begins the period again.
 */
final readonly class SquareReading
{
    /** The most payouts read for one page, since each is read with its entries. */
    private const int PAYOUTS_PER_PAGE = 20;

    /** The entries of a payout that take back money of earlier charges. */
    private const array RETURNS = ['REFUND', 'DISPUTE', 'OPEN_DISPUTE'];

    /** The entries of a payout that are themselves a fee, or a fee given back. */
    private const array FEES = ['DEPOSIT_FEE', 'DEPOSIT_FEE_REVERSED', 'FEE', 'TAX_ON_FEE', 'THIRD_PARTY_FEE', 'THIRD_PARTY_FEE_REFUND'];

    /** The most pages of entries read for one payout. */
    private const int ENTRY_PAGES = 50;

    /**
     * @param  SquareSdk  $sdk  Square's SDK, which makes every call.
     */
    public function __construct(private SquareSdk $sdk) {}

    /**
     * One page of the payouts paid over a period, at every location the settings name in turn.
     *
     * @param  PaymentPeriodRequest  $request  The period and the page.
     * @param  SquareSettings  $settings  The settings.
     * @return PaymentSettlementPage|Refusal A refusal with code `malformed` for a cursor it did not give;
     *                                       `unavailable` for settings that are not complete, Square
     *                                       refusing the call or no longer taking the cursor, a payout of
     *                                       the page still on its way, or a payout that does not add up.
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     * @throws PluginNonsense When an answer is not of the form Square documents.
     */
    public function settlements(PaymentPeriodRequest $request, SquareSettings $settings): PaymentSettlementPage|Refusal
    {
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return $refused;
        }
        $locations = $settings->everyLocation();
        $place = self::place($request->page->cursor, count($locations));
        if ($place === null) {
            return self::cursorRefused();
        }
        [$index, $squareCursor] = $place;
        $asked = new ListPayoutsRequest([
            'locationId' => $locations[$index],
            'beginTime' => SquareTerms::timeText($request->from),
            'endTime' => SquareTerms::timeText($request->until),
            'sortOrder' => 'ASC',
            'limit' => min($request->page->limit, self::PAYOUTS_PER_PAGE),
            'cursor' => $squareCursor,
        ]);
        $sdk = $this->sdk;
        $answer = $sdk->call($settings, 'payouts', false, static fn (SquareClient $square): mixed => $sdk->onePage($square->payouts, '_list', $asked));
        if ($answer instanceof Refusal) {
            return $answer;
        }
        if ($answer instanceof SquareApiException) {
            return $squareCursor !== null && $answer->getStatusCode() === 400 ? self::cursorLapsed() : self::refused('listing the payouts', $answer);
        }
        if (! $answer instanceof ListPayoutsResponse) {
            throw new \LogicException('The SDK\'s list of payouts answers its list.');
        }
        $settlements = [];
        foreach ($answer->getPayouts() ?? [] as $payout) {
            $status = SquareTerms::filled($payout->getStatus());
            if ($status === 'FAILED') {
                continue;
            }
            if ($status !== 'PAID') {
                return new Refusal(RefusalCode::Unavailable, 'A payout of the period is still on its way, so the period is read again once Square has paid it.', 'A page holds a payout that is neither paid nor failed.');
            }
            $settlement = $this->settlement($payout, $settings);
            if ($settlement instanceof Refusal) {
                return $settlement;
            }
            $settlements[] = $settlement;
        }

        return new PaymentSettlementPage($settlements, self::next($index, SquareTerms::filled($answer->getCursor()), count($locations)));
    }

    /**
     * One page of the payments taken at the register's locations over a period: at each location in
     * turn, those made in the period, and then those changed in it that were made before it.
     *
     * @param  PaymentPeriodRequest  $request  The period and the page.
     * @param  SquareSettings  $settings  The settings.
     * @return PaymentOutsidePage|Refusal A refusal with code `malformed` for a cursor it did not give;
     *                                    `unavailable` for settings that are not complete, or Square
     *                                    refusing the call or no longer taking the cursor.
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     * @throws PluginNonsense When an answer is not of the form Square documents.
     */
    public function outsidePayments(PaymentPeriodRequest $request, SquareSettings $settings): PaymentOutsidePage|Refusal
    {
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return $refused;
        }
        $locations = $settings->readLocations();
        $place = self::place($request->page->cursor, 2 * count($locations));
        if ($place === null) {
            return self::cursorRefused();
        }
        [$index, $squareCursor] = $place;
        $location = $locations[intdiv($index, 2)];
        $changed = $index % 2 === 1;
        $period = $changed
            ? ['updatedAtBeginTime' => SquareTerms::timeText($request->from), 'updatedAtEndTime' => SquareTerms::timeText($request->until), 'sortField' => 'UPDATED_AT']
            : ['beginTime' => SquareTerms::timeText($request->from), 'endTime' => SquareTerms::timeText($request->until)];
        $asked = new ListPaymentsRequest([
            'locationId' => $location,
            ...$period,
            'sortOrder' => 'ASC',
            'limit' => min($request->page->limit, 100),
            'cursor' => $squareCursor,
        ]);
        $sdk = $this->sdk;
        $answer = $sdk->call($settings, 'payments', false, static fn (SquareClient $square): mixed => $sdk->onePage($square->payments, '_list', $asked));
        if ($answer instanceof Refusal) {
            return $answer;
        }
        if ($answer instanceof SquareApiException) {
            return $squareCursor !== null && $answer->getStatusCode() === 400 ? self::cursorLapsed() : self::refused('listing the payments', $answer);
        }
        if (! $answer instanceof ListPaymentsResponse) {
            throw new \LogicException('The SDK\'s list of payments answers its list.');
        }
        $completed = array_values(array_filter(
            $answer->getPayments() ?? [],
            static fn (SquarePayment $payment): bool => $payment->getStatus() === 'COMPLETED'
                && ! (SquareTerms::ownPayment($payment, $settings->applicationId) && SquareTerms::isDigest(SquareTerms::filled($payment->getReferenceId())))
                && ! ($changed && self::madeWithin($payment, $request)),
        ));
        $orders = $this->orders($completed, $location, $settings);
        if ($orders instanceof Refusal) {
            return $orders;
        }
        $returnedTax = $this->returnedTax($completed, $orders, $location, $settings);
        if ($returnedTax instanceof Refusal) {
            return $returnedTax;
        }
        $addresses = $this->customerAddresses($completed, $settings);
        if ($addresses instanceof Refusal) {
            return $addresses;
        }
        $names = $this->locationNames($settings);
        if ($names instanceof Refusal) {
            return $names;
        }
        $payments = [];
        foreach ($completed as $payment) {
            $payments[] = $this->outsidePayment($payment, $orders, $returnedTax, $addresses, $names, $settings);
        }

        return new PaymentOutsidePage($payments, self::next($index, SquareTerms::filled($answer->getCursor()), 2 * count($locations)));
    }

    /**
     * A payout with its entries, as a settlement.
     *
     * @param  Payout  $payout  The payout, as Square's SDK reads it.
     * @param  SquareSettings  $settings  The settings.
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     * @throws PluginNonsense When the payout is not of the form Square documents.
     */
    private function settlement(Payout $payout, SquareSettings $settings): PaymentSettlement|Refusal
    {
        $id = SquareTerms::filled($payout->getId());
        $net = SquareTerms::moneyOf($payout->getAmountMoney());
        $at = SquareTerms::time($payout->getUpdatedAt()) ?? SquareTerms::time($payout->getCreatedAt());
        if (! SquareTerms::isId($id) || $net === null || $at === null) {
            throw new PluginNonsense('Square\'s payout does not carry its id, its amount and when it was created.');
        }
        $id = (string) $id;
        $sums = ['charged' => 0, 'returned' => 0, 'fees' => 0, 'adjusted' => 0];
        $charges = [];
        $read = 0;
        $asked = new ListEntriesPayoutsRequest(['payoutId' => $id, 'limit' => 100]);
        // The SDK reads the entries page by page as it is asked for each, following Square's cursor.
        foreach ($this->sdk->pages($settings, 'payouts', static fn (SquareClient $square): Pager => $square->payouts->listEntries($asked)) as $page) {
            if ($page instanceof Refusal) {
                return $page;
            }
            if ($page instanceof SquareApiException) {
                return self::refused('listing a payout\'s entries', $page);
            }
            if ($read === self::ENTRY_PAGES) {
                return self::tooManyEntries($id);
            }
            $read++;
            foreach ($page->getItems() as $entry) {
                if (! $entry instanceof PayoutEntry) {
                    throw new PluginNonsense('Square\'s payout entry is not an object.');
                }
                $sums = self::summed($sums, $entry, $net->currency);
                $payment = SquareTerms::filled($entry->getTypeChargeDetails()?->getPaymentId());
                if ($entry->getType() === 'CHARGE' && $payment !== null && PaymentFields::isCompanyReference($payment)) {
                    $charges[] = $payment;
                }
            }
        }

        return self::settled($id, $at, $net, $sums, array_values(array_unique($charges)));
    }

    /**
     * The refusal of a payout with more entries than one read takes.
     *
     * @param  string  $id  The payout's id.
     */
    private static function tooManyEntries(string $id): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, "Square's payout {$id} has more entries than one read takes.", 'A payout is read with at most '.self::ENTRY_PAGES.' pages of entries.');
    }

    /**
     * The sums of a payout's entries with one more entry added: a charge's gross to what was charged, a
     * refund's or a dispute's gross taken back to what was returned, the gross taken of an entry that is
     * itself a fee to the fees (and one given back taken off them), every entry's fee to the fees, and
     * the gross of any other entry, such as a hold or a reserve released, to the adjustments.
     *
     * @param  array{charged: int, returned: int, fees: int, adjusted: int}  $sums  The sums so far.
     * @param  PayoutEntry  $entry  The entry, as Square's SDK reads it.
     * @param  string  $currency  The payout's currency.
     * @return array{charged: int, returned: int, fees: int, adjusted: int}
     *
     * @throws PluginNonsense When the entry does not carry its gross amount in the payout's currency.
     */
    private static function summed(array $sums, PayoutEntry $entry, string $currency): array
    {
        $gross = SquareTerms::moneyOf($entry->getGrossAmountMoney());
        $fee = SquareTerms::moneyOf($entry->getFeeAmountMoney());
        if ($gross === null || $gross->currency !== $currency || ($fee !== null && $fee->currency !== $currency)) {
            throw new PluginNonsense('Square\'s payout entry does not carry its gross amount in the payout\'s currency.');
        }
        $type = SquareTerms::filled($entry->getType());
        if ($type === 'CHARGE' && $gross->amount >= 0) {
            $sums['charged'] += $gross->amount;
        } elseif (in_array($type, self::RETURNS, true) && $gross->amount <= 0) {
            $sums['returned'] -= $gross->amount;
        } elseif (in_array($type, self::FEES, true)) {
            $sums['fees'] -= $gross->amount;
        } else {
            $sums['adjusted'] += $gross->amount;
        }
        $sums['fees'] += $fee === null ? 0 : $fee->amount;

        return $sums;
    }

    /**
     * A payout as a settlement, from its entries' sums. What the entries do not account for is a fee
     * Square took from the payout itself where the payout came to less, and an adjustment where it came
     * to more; fees given back on refunds beyond those charged are an adjustment too, since fees are
     * never below nothing.
     *
     * @param  string  $id  The payout's id.
     * @param  \DateTimeImmutable  $at  When it was paid out.
     * @param  Money  $net  What it paid out, which may be below nothing.
     * @param  array{charged: int, returned: int, fees: int, adjusted: int}  $sums  Its entries' sums.
     * @param  list<string>  $charges  The payments of its charges.
     *
     * @throws PluginNonsense When it does not add up.
     */
    private static function settled(string $id, \DateTimeImmutable $at, Money $net, array $sums, array $charges): PaymentSettlement
    {
        $fees = $sums['fees'];
        $adjusted = $sums['adjusted'];
        $unaccounted = $sums['charged'] - $sums['returned'] - $fees + $adjusted - $net->amount;
        if ($unaccounted > 0) {
            $fees += $unaccounted;
        } else {
            $adjusted -= $unaccounted;
        }
        if ($fees < 0) {
            $adjusted -= $fees;
            $fees = 0;
        }
        $currency = $net->currency;

        return new PaymentSettlement(
            $id,
            $at,
            new Money($sums['charged'], $currency),
            new Money($fees, $currency),
            $net,
            $charges,
            $sums['returned'] === 0 ? null : new Money($sums['returned'], $currency),
            $adjusted === 0 ? null : new Money($adjusted, $currency),
        );
    }

    /**
     * A completed payment as one taken outside: with its share of its order's tax, what was given back
     * of it, its share of the tax its order's return orders gave back ({@see givenBackShareOf()}), and the
     * buyer's address, else its customer's.
     *
     * @param  SquarePayment  $payment  The payment, as Square's SDK reads it.
     * @param  array<string, array{tax: ?Money, tenders: list<array{0: string, 1: int}>}>  $orders  What each order says, by its id.
     * @param  array<string, Money>  $returnedTax  The tax given back of each sale's order, by the order's id.
     * @param  array<string, string>  $addresses  Each customer's email address, by the customer's id.
     * @param  array<string, string>  $names  Each location's name, by its id.
     * @param  SquareSettings  $settings  The settings.
     *
     * @throws PluginNonsense When the payment is not of the form Square documents.
     */
    private function outsidePayment(SquarePayment $payment, array $orders, array $returnedTax, array $addresses, array $names, SquareSettings $settings): PaymentOutsidePayment
    {
        $id = SquareTerms::filled($payment->getId());
        $amount = SquareTerms::moneyOf($payment->getTotalMoney()) ?? SquareTerms::moneyOf($payment->getAmountMoney());
        $at = SquareTerms::time($payment->getCreatedAt());
        if ($id === null || $amount === null || $at === null) {
            throw new PluginNonsense('Square\'s payment does not carry its id, its amount and when it was created.');
        }
        $order = SquareTerms::filled($payment->getOrderId());
        $read = $order === null ? null : ($orders[$order] ?? null);
        $tax = $read === null ? null : self::shareOf($read['tax'], $read['tenders'], $id);
        $givenBack = SquareTerms::moneyOf($payment->getRefundedMoney());
        $location = SquareTerms::filled($payment->getLocationId());
        $email = SquareTerms::filled($payment->getBuyerEmailAddress());
        $customer = SquareTerms::filled($payment->getCustomerId());
        $email = self::isAddress($email) ? $email : ($customer === null ? null : ($addresses[$customer] ?? null));
        $tax = $tax !== null && $tax->currency === $amount->currency ? $tax : null;
        $givenBack = $givenBack !== null && $givenBack->amount > 0 && $givenBack->currency === $amount->currency ? $givenBack : null;
        $givenBackTax = $read === null || $tax === null ? null : self::givenBackShareOf($read['tax'], $returnedTax[$order] ?? null, $read['tenders'], $id);
        $givenBackTax = $givenBackTax !== null && $givenBackTax->amount > 0 && $givenBackTax->currency === $amount->currency ? $givenBackTax : null;

        return new PaymentOutsidePayment(
            $id,
            SquareTerms::ownReference($payment, $settings->applicationId),
            $amount,
            $tax,
            $at,
            $location === null ? null : mb_substr($names[$location] ?? $location, 0, PaymentFields::WORDS_MAX_LENGTH),
            $email,
            $customer !== null && PaymentFields::isCompanyReference($customer) ? $customer : null,
            $givenBack,
            $givenBackTax,
        );
    }

    /**
     * A payment's share of an order's amount, such as its tax: the whole where the order names no tender
     * of a payment, and otherwise shared among its payments by their amounts, the rest to the last
     * ({@see SquareTerms::share()}); null where the order names other payments and not this one.
     *
     * @param  ?Money  $whole  The order's amount; null where it has none.
     * @param  list<array{0: string, 1: int}>  $tenders  The order's payments, each its id and amount, in the order's order.
     * @param  string  $paymentId  The payment.
     */
    private static function shareOf(?Money $whole, array $tenders, string $paymentId): ?Money
    {
        if ($whole === null || $tenders === []) {
            return $whole;
        }
        $place = array_search($paymentId, array_column($tenders, 0), true);
        if (! is_int($place)) {
            return null;
        }

        return new Money(SquareTerms::share($whole->amount, array_column($tenders, 1), $place), $whole->currency);
    }

    /**
     * A payment's share of the tax given back of an order, held to its share of the order's tax: the
     * tax given back is shared as the tax is ({@see shareOf()}), a share past the payment's share of the
     * tax is cut to it, and what is cut goes to the earlier payments that have room, in order. So no
     * payment gives back more tax than it collected, and the shares add up to what was given back
     * wherever that is no more than the order collected. Null as {@see shareOf()} answers.
     *
     * @param  ?Money  $tax  The order's tax; null where it has none.
     * @param  ?Money  $givenBack  The tax given back of it; null where it says none.
     * @param  list<array{0: string, 1: int}>  $tenders  The order's payments, each its id and amount, in the order's order.
     * @param  string  $paymentId  The payment.
     */
    private static function givenBackShareOf(?Money $tax, ?Money $givenBack, array $tenders, string $paymentId): ?Money
    {
        if ($tax === null || $givenBack === null || $tax->currency !== $givenBack->currency) {
            return self::shareOf($givenBack, $tenders, $paymentId);
        }
        if ($tenders === []) {
            return new Money(min($givenBack->amount, $tax->amount), $givenBack->currency);
        }
        $place = array_search($paymentId, array_column($tenders, 0), true);
        if (! is_int($place)) {
            return null;
        }
        $weights = array_column($tenders, 1);
        $shares = [];
        $cut = 0;
        foreach (array_keys($weights) as $at) {
            $room = max(0, SquareTerms::share($tax->amount, $weights, $at));
            $wanted = max(0, SquareTerms::share($givenBack->amount, $weights, $at));
            $shares[$at] = [min($wanted, $room), $room];
            $cut += max(0, $wanted - $room);
        }
        foreach (array_keys($shares) as $at) {
            $more = min($cut, $shares[$at][1] - $shares[$at][0]);
            $shares[$at][0] += $more;
            $cut -= $more;
        }

        return new Money($shares[$place][0], $givenBack->currency);
    }

    /**
     * What each payment's order says, read in one call: the tax it collected and its payments, each its
     * id and amount. What is given back is never read from it: Square keeps a return in an order of its
     * own, and leaves the sale's order as it was ({@see returnedTax()}).
     *
     * @param  list<SquarePayment>  $payments  The payments.
     * @param  string  $location  Their location.
     * @param  SquareSettings  $settings  The settings.
     * @return array<string, array{tax: ?Money, tenders: list<array{0: string, 1: int}>}>|Refusal By the order's id.
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     */
    private function orders(array $payments, string $location, SquareSettings $settings): array|Refusal
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (SquarePayment $payment): ?string => SquareTerms::filled($payment->getOrderId()), $payments))));
        if ($ids === []) {
            return [];
        }
        $read = $this->ordersOf($ids, $location, $settings, 'reading the payments\' orders');
        if ($read instanceof Refusal) {
            return $read;
        }
        $orders = [];
        foreach ($read as $order) {
            $id = SquareTerms::filled($order->getId());
            if ($id === null) {
                continue;
            }
            $tax = SquareTerms::moneyOf($order->getTotalTaxMoney());
            $tax = $tax !== null && $tax->amount >= 0 ? $tax : null;
            $tenders = [];
            foreach ($order->getTenders() ?? [] as $tender) {
                $payment = SquareTerms::filled($tender->getPaymentId());
                $paid = SquareTerms::moneyOf($tender->getAmountMoney());
                if ($payment !== null && $paid !== null) {
                    $tenders[] = [$payment, $paid->amount];
                }
            }
            $orders[$id] = ['tax' => $tax, 'tenders' => $tenders];
        }

        return $orders;
    }

    /**
     * Orders by their ids, read in one call.
     *
     * @param  list<string>  $ids  The orders' ids.
     * @param  string  $location  Their location.
     * @param  SquareSettings  $settings  The settings.
     * @param  string  $what  What is read, for a refusal's message.
     * @return list<Order>|Refusal
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     */
    private function ordersOf(array $ids, string $location, SquareSettings $settings, string $what): array|Refusal
    {
        $asked = new BatchGetOrdersRequest(['locationId' => $location, 'orderIds' => $ids]);
        $answer = $this->sdk->call($settings, 'orders', false, static fn (SquareClient $square): BatchGetOrdersResponse => $square->orders->batchGet($asked));
        if ($answer instanceof Refusal) {
            return $answer;
        }
        if ($answer instanceof SquareApiException) {
            return self::refused($what, $answer);
        }

        return array_values($answer->getOrders() ?? []);
    }

    /**
     * The tax given back of the sale's order of each payment that lists refunds, by the order's id. Square
     * keeps the return a refund makes in an order of its own, the refund's `order_id`, whose
     * `return_amounts.tax_money` is the tax given back, and leaves the sale's order as it was: so each
     * refund the payment lists is read, a refund that failed or was rejected left out, and the return
     * orders read in one call for each hundred. A payment whose order collected no tax is not read for it.
     *
     * @param  list<SquarePayment>  $payments  The payments.
     * @param  array<string, array{tax: ?Money, tenders: list<array{0: string, 1: int}>}>  $orders  What each sale's order says, by its id.
     * @param  string  $location  Their location.
     * @param  SquareSettings  $settings  The settings.
     * @return array<string, Money>|Refusal By the sale's order; a refusal with code `unavailable` where a
     *                                      refund or a return order could not be read.
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     * @throws PluginNonsense When a payment lists a refund by an id not of Square's form.
     */
    private function returnedTax(array $payments, array $orders, string $location, SquareSettings $settings): array|Refusal
    {
        $byOrder = [];
        foreach ($payments as $payment) {
            $sale = SquareTerms::filled($payment->getOrderId());
            if ($sale === null || ($orders[$sale]['tax']->amount ?? 0) <= 0) {
                continue;
            }
            foreach ($payment->getRefundIds() ?? [] as $refundId) {
                if (! SquareTerms::isId($refundId)) {
                    throw new PluginNonsense('Square listed a refund of a payment by an id not of its form.');
                }
                $answer = $this->sdk->call($settings, 'refunds', false, static fn (SquareClient $square): GetPaymentRefundResponse => $square->refunds->get(new GetRefundsRequest(['refundId' => $refundId])));
                if ($answer instanceof Refusal) {
                    return $answer;
                }
                $refund = $answer instanceof GetPaymentRefundResponse ? $answer->getRefund() : null;
                if ($refund === null) {
                    return self::refused('showing a refund of a payment', $answer instanceof SquareApiException ? $answer : 'status 200');
                }
                $order = SquareTerms::filled($refund->getOrderId());
                if ($order === null || in_array($refund->getStatus(), ['FAILED', 'REJECTED'], true)) {
                    continue;
                }
                $byOrder[$order] = $sale;
            }
        }
        $returned = [];
        foreach (array_chunk(array_keys($byOrder), 100) as $ids) {
            $read = $this->ordersOf(array_map('strval', $ids), $location, $settings, 'reading the refunds\' return orders');
            if ($read instanceof Refusal) {
                return $read;
            }
            foreach ($read as $order) {
                $id = SquareTerms::filled($order->getId());
                $tax = SquareTerms::moneyOf($order->getReturnAmounts()?->getTaxMoney());
                if ($id === null || $tax === null || $tax->amount <= 0 || ! isset($byOrder[$id])) {
                    continue;
                }
                $sale = $byOrder[$id];
                $before = $returned[$sale] ?? null;
                if ($before === null || $before->currency === $tax->currency) {
                    $returned[$sale] = new Money(($before === null ? 0 : $before->amount) + $tax->amount, $tax->currency);
                }
            }
        }

        return $returned;
    }

    /**
     * The email address of each customer the payments name where the buyer gave none, read in one call.
     *
     * @param  list<SquarePayment>  $payments  The payments.
     * @param  SquareSettings  $settings  The settings.
     * @return array<string, string>|Refusal By the customer's id.
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     */
    private function customerAddresses(array $payments, SquareSettings $settings): array|Refusal
    {
        $ids = [];
        foreach ($payments as $payment) {
            $customer = SquareTerms::filled($payment->getCustomerId());
            if ($customer !== null && ! self::isAddress(SquareTerms::filled($payment->getBuyerEmailAddress())) && PaymentFields::isCompanyReference($customer)) {
                $ids[$customer] = true;
            }
        }
        if ($ids === []) {
            return [];
        }
        $asked = new BulkRetrieveCustomersRequest(['customerIds' => array_map('strval', array_keys($ids))]);
        $answer = $this->sdk->call($settings, 'customers', false, static fn (SquareClient $square): BulkRetrieveCustomersResponse => $square->customers->bulkRetrieveCustomers($asked));
        if ($answer instanceof Refusal) {
            return $answer;
        }
        if ($answer instanceof SquareApiException) {
            return self::refused('reading the payments\' customers', $answer);
        }
        $addresses = [];
        foreach ($answer->getResponses() ?? [] as $id => $response) {
            $email = SquareTerms::filled($response->getCustomer()?->getEmailAddress());
            if (isset($ids[$id]) && self::isAddress($email)) {
                $addresses[$id] = (string) $email;
            }
        }

        return $addresses;
    }

    /**
     * Whether a text is an email address short enough to hand over.
     *
     * @param  ?string  $email  The text.
     */
    private static function isAddress(?string $email): bool
    {
        return $email !== null && mb_strlen($email) <= PaymentFields::WORDS_MAX_LENGTH && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * Whether a payment was made within the period read, so it was read already by the time it was made.
     *
     * @param  SquarePayment  $payment  The payment.
     * @param  PaymentPeriodRequest  $request  The period.
     */
    private static function madeWithin(SquarePayment $payment, PaymentPeriodRequest $request): bool
    {
        $at = SquareTerms::time($payment->getCreatedAt());

        return $at !== null && $at >= $request->from && $at <= $request->until;
    }

    /**
     * The name of each of the seller's locations.
     *
     * @param  SquareSettings  $settings  The settings.
     * @return array<string, string>|Refusal By the location's id.
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     */
    private function locationNames(SquareSettings $settings): array|Refusal
    {
        $answer = $this->sdk->call($settings, 'locations', false, static fn (SquareClient $square): ListLocationsResponse => $square->locations->list());
        if ($answer instanceof Refusal) {
            return $answer;
        }
        if ($answer instanceof SquareApiException) {
            return self::refused('listing the locations', $answer);
        }
        $names = [];
        foreach ($answer->getLocations() ?? [] as $location) {
            $id = SquareTerms::filled($location->getId());
            $name = SquareTerms::filled($location->getName());
            if ($id !== null && $name !== null && PaymentFields::isWords($name)) {
                $names[$id] = $name;
            }
        }

        return $names;
    }

    /**
     * The cursor of the page after one: Square's next cursor at the same place, else the first page of
     * the next place; null after the last.
     *
     * @param  int  $index  The place read.
     * @param  ?string  $squareCursor  Square's cursor of the next page there; null where there is none.
     * @param  int  $places  How many places are read.
     */
    private static function next(int $index, ?string $squareCursor, int $places): ?string
    {
        return match (true) {
            $squareCursor !== null => $index.':'.$squareCursor,
            $index + 1 < $places => ($index + 1).':',
            default => null,
        };
    }

    /**
     * Where a cursor says to start; null for a cursor this plugin did not give.
     *
     * @param  ?string  $cursor  The cursor, the place, a colon and Square's cursor there; null for the first page.
     * @param  int  $places  How many places are read.
     * @return ?array{0: int, 1: ?string}
     */
    private static function place(?string $cursor, int $places): ?array
    {
        if ($places === 0) {
            return null;
        }
        if ($cursor === null) {
            return [0, null];
        }
        if (preg_match('/^(0|[1-9]\d{0,2}):(\S*)\z/', $cursor, $match) !== 1 || (int) $match[1] >= $places) {
            return null;
        }

        return [(int) $match[1], $match[2] === '' ? null : $match[2]];
    }

    /**
     * The refusal of a cursor Square no longer takes, since its cursors live minutes.
     */
    private static function cursorLapsed(): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, 'Square no longer takes the page\'s cursor, so the period is read again from its start.', 'Square refused the cursor of a page, which it keeps for minutes.');
    }

    /**
     * The refusal of a cursor this plugin did not give.
     */
    private static function cursorRefused(): Refusal
    {
        return new Refusal(RefusalCode::Malformed, 'That page is not one this plugin gave.', 'The cursor is not one this plugin handed back.');
    }

    /**
     * The refusal of a call Square refused.
     *
     * @param  string  $what  What was asked, for the message.
     * @param  SquareApiException|string  $answer  Square's answer, as the SDK throws it; or what it was,
     *                                             for one the SDK read and that lacked what was asked.
     */
    private static function refused(string $what, SquareApiException|string $answer): Refusal
    {
        $described = is_string($answer) ? $answer : SquareTerms::describe($answer);

        return new Refusal(RefusalCode::Unavailable, "Square refused {$what} ({$described}).", 'The outside system refused the call.');
    }
}
