<?php

declare(strict_types=1);

namespace Plugins\Square;

use App\Contracts\Capabilities\ExternalPayment;
use App\Contracts\Capabilities\ExternalPaymentPage;
use App\Contracts\Capabilities\PaymentPeriodRequest;
use App\Contracts\Capabilities\PaymentSettlement;
use App\Contracts\Capabilities\PaymentSettlementItem;
use App\Contracts\Capabilities\PaymentSettlementPage;
use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\PluginNonsense;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Payments\PaymentSettlementItemType;
use App\Enums\ReadIn\ExternalSaleChannel;
use App\Support\Integrations\PaymentFields;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;
use Square\Catalog\Requests\BatchGetCatalogObjectsRequest;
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
use Square\Types\BatchGetCatalogObjectsResponse;
use Square\Types\BatchGetOrdersResponse;
use Square\Types\BulkRetrieveCustomersResponse;
use Square\Types\CatalogObject;
use Square\Types\CatalogObjectCategory;
use Square\Types\GetPaymentRefundResponse;
use Square\Types\ListLocationsResponse;
use Square\Types\ListPaymentsResponse;
use Square\Types\ListPayoutsResponse;
use Square\Types\Money as SquareMoney;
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
 * register and Square knows one, and when Square last changed it. A payment this plugin's own application made carries the system's
 * reference where it is of the system's form, so the core reads it in only once; one whose reference
 * Square kept only as its digest is left out, since it is the system's own and cannot be marked so; any
 * other payment of the application is read in with no reference.
 *
 * A payment made on one of the seller's Square invoices is a payment at the invoice's location like any
 * other, so it is read with the rest where that location is one the settings name. It is reported on the
 * channel Invoice where Square says the product it was made through is its invoices
 * (`application_details.square_product`, INVOICES, as Square's reference of the payment's application
 * details documents it), and on the channel Register otherwise. Nothing of the invoice itself is read.
 *
 * Where the settings name the catalogue items or categories whose sales are donations (docs/design.md
 * PAY-18), a payment carries its share of its order's donation lines, shared as the tax is, and the
 * donation lines its own refunds' return orders gave back, held to its share and to what it gave back;
 * the tax given back is held so too, and neither is moved to a payment of the order that was not
 * refunded. A refund that names no line given back gives back nothing of a donation, and the read says
 * so in one warning. A line is a donation where the item of the
 * variation it names, as Square's catalogue reads it, is named, or one of the item's categories or its
 * reporting category is. A line that names no catalogue variation, such as a custom amount, never is.
 * Nothing is read of the catalogue where the setting is empty.
 *
 * A cursor it hands back is the place it reached, a colon and Square's own cursor there as Square gave
 * it; one it did not give is refused, and one Square no longer takes, since Square's live minutes, is
 * answered as unavailable, so the core begins the period again.
 */
final readonly class SquareReading
{
    /** The product of Square's a payment made on one of the seller's invoices names as the one it was made through. */
    private const string INVOICES = 'INVOICES';

    /** The most payouts read for one page, since each is read with its entries. */
    private const int PAYOUTS_PER_PAGE = 20;

    /** The entries of a payout that take back money of earlier charges. */
    private const array RETURNS = ['REFUND', 'DISPUTE', 'OPEN_DISPUTE'];

    /** The entries of a payout that are themselves a fee, or a fee given back. */
    private const array FEES = ['DEPOSIT_FEE', 'DEPOSIT_FEE_REVERSED', 'FEE', 'TAX_ON_FEE', 'THIRD_PARTY_FEE', 'THIRD_PARTY_FEE_REFUND'];

    /** The most pages of entries read for one payout. */
    private const int ENTRY_PAGES = 50;

    /** The most catalogue objects Square reads in one call of its catalogue's batch read. */
    private const int CATALOGUE_BATCH = 1000;

    /** The most orders Square reads in one call of its orders' batch read. */
    private const int ORDER_BATCH = 100;

    /**
     * @param  SquareSdk  $sdk  Square's SDK, which makes every call.
     * @param  LoggerInterface  $log  The log, which is given no id of a customer and no amount.
     */
    public function __construct(private SquareSdk $sdk, private LoggerInterface $log) {}

    /**
     * One page of the payouts paid over a period, at every location the settings name in turn.
     *
     * @param  PaymentPeriodRequest  $request  The period and the page.
     * @param  SquareSettings  $settings  The settings.
     * @return PaymentSettlementPage|Refusal A refusal with code `invalidArgument` for a cursor it did not give;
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
     * @return ExternalPaymentPage|Refusal A refusal with code `invalidArgument` for a cursor it did not give;
     *                                     `unavailable` for settings that are not complete, or Square
     *                                     refusing a call, its catalogue's among them, or no longer taking
     *                                     the cursor.
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     * @throws PluginNonsense When an answer is not of the form Square documents.
     */
    public function listExternalPayments(PaymentPeriodRequest $request, SquareSettings $settings): ExternalPaymentPage|Refusal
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
        $givenBack = $this->givenBackOfPayments($completed, $orders, $location, $settings);
        if ($givenBack instanceof Refusal) {
            return $givenBack;
        }
        [$returns, $unitemized] = $givenBack;
        $donations = $this->donationVariations($orders, $returns, $settings);
        if ($donations instanceof Refusal) {
            return $donations;
        }
        $this->warnOfUnitemized($unitemized, $orders, $donations);
        $figures = [];
        foreach ($completed as $payment) {
            $figure = self::figures($payment, $orders, $donations);
            if ($figure !== null) {
                $figures[$figure['id']] = $figure;
            }
        }
        $allotted = self::allotted($returns, $figures, $donations);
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
            $payments[] = $this->makeExternalPayment($payment, $figures, $allotted, $addresses, $names, $settings);
        }

        return new ExternalPaymentPage($payments, self::next($index, SquareTerms::filled($answer->getCursor()), 2 * count($locations)));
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
        $items = [];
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
                $items[] = self::item($entry, $net->currency);
                $payment = SquareTerms::filled($entry->getTypeChargeDetails()?->getPaymentId());
                if ($entry->getType() === 'CHARGE' && $payment !== null && PaymentFields::isProviderReference($payment)) {
                    $charges[] = $payment;
                }
            }
        }

        return self::settled($id, $at, $net, $sums, array_values(array_unique($charges)), $items);
    }

    /**
     * One entry of a payout as an item of it (INT-18): a charge by its payment's id, a refund by its refund's
     * id, a dispute by its dispute's id, taken back or, above nothing, given back, a fee by the entry's id, and
     * any other entry as an adjustment by the entry's id; each with its gross and its fee. Square's own words
     * for the entries and their details are its payout entries' (docs/design.md section 21, to confirm).
     *
     * @param  PayoutEntry  $entry  The entry, as Square's SDK reads it.
     * @param  string  $currency  The payout's currency, which {@see summed()} checked the entry is in.
     *
     * @throws PluginNonsense When the entry has no id.
     */
    private static function item(PayoutEntry $entry, string $currency): PaymentSettlementItem
    {
        $gross = SquareTerms::moneyOf($entry->getGrossAmountMoney()) ?? new Money(0, $currency);
        $fee = SquareTerms::moneyOf($entry->getFeeAmountMoney()) ?? new Money(0, $currency);
        $type = SquareTerms::filled($entry->getType());
        $own = SquareTerms::filled($entry->getId());
        if ($own === null || ! PaymentFields::isProviderRecordId($own)) {
            throw new PluginNonsense('Square\'s payout entry has no id.');
        }
        [$itemType, $reference] = match (true) {
            $type === 'CHARGE' => [PaymentSettlementItemType::Payment, SquareTerms::filled($entry->getTypeChargeDetails()?->getPaymentId())],
            $type === 'REFUND' => [PaymentSettlementItemType::Refund, SquareTerms::filled($entry->getTypeRefundDetails()?->getRefundId())],
            $type === 'DISPUTE' || $type === 'OPEN_DISPUTE' => [$gross->amount > 0 ? PaymentSettlementItemType::DisputeReversal : PaymentSettlementItemType::Dispute, SquareTerms::filled($entry->getTypeDisputeDetails()?->getDisputeId() ?? $entry->getTypeOpenDisputeDetails()?->getDisputeId())],
            in_array($type, self::FEES, true) => [PaymentSettlementItemType::Fee, null],
            default => [PaymentSettlementItemType::Adjustment, null],
        };
        if ($itemType === PaymentSettlementItemType::Payment && $gross->amount < 0) {
            $itemType = PaymentSettlementItemType::Adjustment;
        }
        $reference = $reference !== null && PaymentFields::isProviderRecordId($reference) ? $reference : $own;

        return new PaymentSettlementItem($itemType, $reference, $gross, $fee);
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
     * @param  list<PaymentSettlementItem>  $items  Its entries as items; what they do not account for is one more,
     *                                              a fee where the payout came to less, an adjustment where it came to more.
     *
     * @throws PluginNonsense When it does not add up.
     */
    private static function settled(string $id, \DateTimeImmutable $at, Money $net, array $sums, array $charges, array $items = []): PaymentSettlement
    {
        $fees = $sums['fees'];
        $adjusted = $sums['adjusted'];
        $unaccounted = $sums['charged'] - $sums['returned'] - $fees + $adjusted - $net->amount;
        if ($unaccounted !== 0 && $items !== []) {
            $items[] = new PaymentSettlementItem($unaccounted > 0 ? PaymentSettlementItemType::Fee : PaymentSettlementItemType::Adjustment, $id.'-unitemized', (new Money($unaccounted, $net->currency))->negated(), new Money(0, $net->currency));
        }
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
            $items,
        );
    }

    /**
     * A completed payment as one taken outside: with its share of its order's tax, what was given back
     * of it, what its own refunds' return orders gave back of the tax and of the donation as each return
     * was given out ({@see allotted()}), held to its share of each and to what it gave back
     * ({@see heldTo()}), its share of its order's donation, when Square last changed it, the buyer's
     * address, else its customer's, and its channel: Invoice where it was made through Square's invoices.
     *
     * @param  SquarePayment  $payment  The payment, as Square's SDK reads it.
     * @param  array<string, array{id: string, amount: Money, tax: ?Money, donation: ?Money, givenBack: ?Money}>  $figures  What each payment of the page took, by its id ({@see figures()}).
     * @param  array<string, array{tax: ?Money, donation: ?Money}>  $allotted  What each payment was given of its refunds' return orders, by its id.
     * @param  array<string, string>  $addresses  Each customer's email address, by the customer's id.
     * @param  array<string, string>  $names  Each location's name, by its id.
     * @param  SquareSettings  $settings  The settings.
     *
     * @throws PluginNonsense When the payment is not of the form Square documents.
     */
    private function makeExternalPayment(SquarePayment $payment, array $figures, array $allotted, array $addresses, array $names, SquareSettings $settings): ExternalPayment
    {
        $figure = $figures[(string) SquareTerms::filled($payment->getId())] ?? null;
        $at = SquareTerms::time($payment->getCreatedAt());
        if ($figure === null || $at === null) {
            throw new PluginNonsense('Square\'s payment does not carry its id, its amount and when it was created.');
        }
        $id = $figure['id'];
        $location = SquareTerms::filled($payment->getLocationId());
        $email = SquareTerms::filled($payment->getBuyerEmailAddress());
        $customer = SquareTerms::filled($payment->getCustomerId());
        $email = self::isAddress($email) ? $email : ($customer === null ? null : ($addresses[$customer] ?? null));
        $givenBackTax = $figure['tax'] === null ? null : self::heldTo($allotted[$id]['tax'] ?? null, $figure['tax'], $figure['givenBack']);
        $givenBackDonation = $figure['donation'] === null ? null : self::heldTo($allotted[$id]['donation'] ?? null, $figure['donation'], $figure['givenBack']);
        $changedAt = SquareTerms::time($payment->getUpdatedAt());

        return new ExternalPayment(
            $id,
            SquareTerms::ownReference($payment, $settings->applicationId),
            $figure['amount'],
            $figure['tax'],
            $at,
            $location === null ? null : mb_substr($names[$location] ?? $location, 0, PaymentFields::WORDS_MAX_LENGTH),
            $email,
            $customer !== null && PaymentFields::isProviderReference($customer) ? $customer : null,
            $figure['givenBack'],
            $givenBackTax,
            $figure['donation'],
            $givenBackDonation,
            $changedAt !== null && $changedAt >= $at ? $changedAt : null,
            $payment->getApplicationDetails()?->getSquareProduct() === self::INVOICES ? ExternalSaleChannel::Invoice : ExternalSaleChannel::Register,
        );
    }

    /**
     * What a payment took, its share of its order's tax and of its order's donation, each shared by
     * {@see shareOf()}, the donation held to what it took, and what was given back of it; each null where
     * it comes to nothing or is of another currency than the payment.
     *
     * @param  SquarePayment  $payment  The payment, as Square's SDK reads it.
     * @param  array<string, array{tax: ?Money, tenders: list<array{0: string, 1: int}>, lines: list<array{0: string, 1: Money}>}>  $orders  What each order says, by its id.
     * @param  array<string, true>  $donations  The catalogue variations that are donations, by their ids.
     * @return ?array{id: string, amount: Money, tax: ?Money, donation: ?Money, givenBack: ?Money} Null where it carries no id or no amount.
     */
    private static function figures(SquarePayment $payment, array $orders, array $donations): ?array
    {
        $id = SquareTerms::filled($payment->getId());
        $amount = SquareTerms::moneyOf($payment->getTotalMoney()) ?? SquareTerms::moneyOf($payment->getAmountMoney());
        if ($id === null || $amount === null) {
            return null;
        }
        $order = SquareTerms::filled($payment->getOrderId());
        $read = $order === null ? null : ($orders[$order] ?? null);
        $tax = $read === null ? null : self::shareOf($read['tax'], $read['tenders'], $id);
        // To confirm, against Square's Payment object, refunded_money (https://developer.squareup.com/reference/square/objects/Payment):
        // whether it counts a refund still pending that may later fail. Where it does, a refund the core writes from it stays in the totals for good.
        $givenBack = SquareTerms::moneyOf($payment->getRefundedMoney());
        $donation = $read === null ? null : self::shareOf(self::donationOf($read['lines'], $donations), $read['tenders'], $id);

        return [
            'id' => $id,
            'amount' => $amount,
            'tax' => $tax !== null && $tax->currency === $amount->currency ? $tax : null,
            'donation' => $donation !== null && $donation->amount > 0 && $donation->currency === $amount->currency ? new Money(min($donation->amount, $amount->amount), $donation->currency) : null,
            'givenBack' => $givenBack !== null && $givenBack->amount > 0 && $givenBack->currency === $amount->currency ? $givenBack : null,
        ];
    }

    /**
     * What a payment was given of its own refunds' return orders of an amount of it, such as its tax or
     * its donation, held to the payment's share of that amount and to what the payment gave back in all;
     * null where it comes to nothing, where nothing was given back, or where the three are not of one
     * currency.
     *
     * @param  ?Money  $returned  What the payment was given of its own refunds' return orders of the amount.
     * @param  Money  $share  The payment's share of the amount.
     * @param  ?Money  $givenBack  What was given back of the payment; null where nothing was.
     */
    private static function heldTo(?Money $returned, Money $share, ?Money $givenBack): ?Money
    {
        if ($returned === null || $givenBack === null || $returned->currency !== $share->currency || $givenBack->currency !== $share->currency) {
            return null;
        }
        $held = min($returned->amount, $share->amount, $givenBack->amount);

        return $held > 0 ? new Money($held, $share->currency) : null;
    }

    /**
     * What each refunded payment is given of its refunds' return orders, of the tax and of the donation,
     * by the payment's id. Each return order's tax given back, and its donation lines given back, are
     * given out to the payments its refunds name in the order the refunds were made (the refund's own
     * time, then its id), each payment taking no more than its refunds of that return gave back and no
     * more than is left of its share held to what it gave back ({@see heldTo()}), until the return's
     * amount is used up: so the payments of one return together are never given more than the return
     * gave back, and a payment whose turn comes after it is used up is given nothing of it. A refund of
     * a payment not read here takes its turn as its own amount allows and is given nothing. A payment is
     * given nothing of a return order its refunds do not name. That Square ever names one return order
     * in refunds of several payments is to confirm. The return orders are given out in the order of
     * their first refunds, so a payment's share used by an earlier return is not given again.
     *
     * @param  array<string, array{tax: ?Money, lines: list<array{0: string, 1: Money}>, refunds: array<string, array{at: int, id: string, amount: ?Money}>}>  $returns  Each return order read, by its id ({@see givenBackOfPayments()}).
     * @param  array<string, array{id: string, amount: Money, tax: ?Money, donation: ?Money, givenBack: ?Money}>  $figures  What each payment of the page took, by its id.
     * @param  array<string, true>  $donations  The catalogue variations that are donations, by their ids.
     * @return array<string, array{tax: ?Money, donation: ?Money}>
     */
    private static function allotted(array $returns, array $figures, array $donations): array
    {
        $rooms = [];
        foreach ($figures as $id => $figure) {
            $rooms[$id] = [
                'tax' => $figure['tax'] === null ? null : self::heldTo($figure['tax'], $figure['tax'], $figure['givenBack']),
                'donation' => $figure['donation'] === null ? null : self::heldTo($figure['donation'], $figure['donation'], $figure['givenBack']),
            ];
        }
        $inTurn = static fn (array $one, array $other): int => [$one['at'], $one['id']] <=> [$other['at'], $other['id']];
        foreach ($returns as $id => $return) {
            uasort($return['refunds'], $inTurn);
            $returns[$id] = $return;
        }
        uasort($returns, static fn (array $one, array $other): int => $inTurn(self::firstOf($one['refunds']), self::firstOf($other['refunds'])));
        $allotted = [];
        foreach ($returns as $return) {
            foreach (['tax' => $return['tax'], 'donation' => self::donationOf($return['lines'], $donations)] as $type => $whole) {
                if ($whole === null) {
                    continue;
                }
                $left = $whole->amount;
                foreach ($return['refunds'] as $payment => $refund) {
                    $payment = (string) $payment;
                    $limit = $refund['amount'] !== null && $refund['amount']->currency === $whole->currency ? $refund['amount']->amount : $left;
                    if (! isset($figures[$payment])) {
                        $left -= min($left, $limit);

                        continue;
                    }
                    $room = $rooms[$payment][$type];
                    $given = $room === null || $room->currency !== $whole->currency ? 0 : max(0, min($left, $limit, $room->amount));
                    if ($given > 0) {
                        $rooms[$payment][$type] = $room->minus(new Money($given, $whole->currency));
                        $allotted[$payment][$type] = ($allotted[$payment][$type] ?? new Money(0, $whole->currency))->plus(new Money($given, $whole->currency));
                    }
                    $left -= $given;
                }
            }
        }

        return array_map(static fn (array $given): array => ['tax' => $given['tax'] ?? null, 'donation' => $given['donation'] ?? null], $allotted);
    }

    /**
     * The first of a return order's refunds, in the order they were made; one that sorts last where it
     * has none.
     *
     * @param  array<string, array{at: int, id: string, amount: ?Money}>  $refunds  Its refunds, in the order they were made.
     * @return array{at: int, id: string, amount: ?Money}
     */
    private static function firstOf(array $refunds): array
    {
        return $refunds === [] ? ['at' => PHP_INT_MAX, 'id' => '', 'amount' => null] : $refunds[array_key_first($refunds)];
    }

    /**
     * What an order's lines that are donations come to: the sum of their totals, in the currency of the
     * first; null where none is, or they come to nothing.
     *
     * @param  list<array{0: string, 1: Money}>  $lines  The lines, each its variation and total.
     * @param  array<string, true>  $donations  The catalogue variations that are donations, by their ids.
     */
    private static function donationOf(array $lines, array $donations): ?Money
    {
        $sum = null;
        foreach ($lines as [$variation, $total]) {
            if (! isset($donations[$variation]) || ($sum !== null && $sum->currency !== $total->currency)) {
                continue;
            }
            $sum = ($sum ?? new Money(0, $total->currency))->plus($total);
        }

        return $sum !== null && $sum->amount > 0 ? $sum : null;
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

        return SquareTerms::share($whole, array_column($tenders, 1), $place);
    }

    /**
     * What each payment's order says, read in one call: the tax it collected, its payments, each its
     * id and amount, and, where the settings name donations, its lines that name a catalogue variation,
     * each the variation and the line's total. What is given back is never read from it: Square keeps a
     * return in an order of its own, and leaves the sale's order as it was ({@see givenBackOfPayments()}).
     *
     * @param  list<SquarePayment>  $payments  The payments.
     * @param  string  $location  Their location.
     * @param  SquareSettings  $settings  The settings.
     * @return array<string, array{tax: ?Money, tenders: list<array{0: string, 1: int}>, lines: list<array{0: string, 1: Money}>}>|Refusal By the order's id.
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
            $lines = [];
            if ($settings->donationCatalogIds !== []) {
                foreach ($order->getLineItems() ?? [] as $line) {
                    $kept = self::line($line->getCatalogObjectId(), $line->getTotalMoney());
                    if ($kept !== null) {
                        $lines[] = $kept;
                    }
                }
            }
            $orders[$id] = ['tax' => $tax, 'tenders' => $tenders, 'lines' => $lines];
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
     * Each return order the payments' refunds name, by its id, with the tax and the lines it gave back
     * and the refunds that name it, and the sale's order of each refund that names no line given back.
     * Square keeps the return a refund makes in an
     * order of its own, the refund's `order_id`, whose `return_amounts.tax_money` is the tax given back
     * and whose `returns[].return_line_items` are the lines given back, and leaves the sale's order as it
     * was. What a return order gave back belongs to the payment its refund names in `payment_id` ("The
     * ID of the payment associated with this refund",
     * https://developer.squareup.com/reference/square/objects/PaymentRefund), else to the payment that
     * lists the refund, and to no other payment of the sale's order ({@see allotted()}): so a payment read
     * again alone reads what its own refunds gave back. Each refund the payment lists is read once, a
     * refund that failed or was rejected left out, and the return orders read in one call for each
     * hundred. A payment's refunds that name one return order are kept as one, at the time and id of the
     * first, of what they came to together. A line given back is
     * kept, as a sale's is ({@see orders()}), where the settings name donations. A payment whose order
     * collected no tax and kept no line is not read for it.
     *
     * A refund by an amount alone, with no return order or a return order that lists no line, says
     * nothing of what was returned, so nothing of a donation is counted as given back by it; its sale's
     * order is handed back, so that the read can say so. Whether the register makes such a refund of an
     * itemized sale is to confirm: Square's page for a refund of a payment,
     * https://developer.squareup.com/reference/square/refunds-api/refund-payment, says nothing of the
     * return order it makes.
     *
     * @param  list<SquarePayment>  $payments  The payments.
     * @param  array<string, array{tax: ?Money, tenders: list<array{0: string, 1: int}>, lines: list<array{0: string, 1: Money}>}>  $orders  What each sale's order says, by its id.
     * @param  string  $location  Their location.
     * @param  SquareSettings  $settings  The settings.
     * @return array{0: array<string, array{tax: ?Money, lines: list<array{0: string, 1: Money}>, refunds: array<string, array{at: int, id: string, amount: ?Money}>}>, 1: list<string>}|Refusal
     *                                                                                                                                                                                           Each return order read, by its id, its refunds by their payment's id;
     *                                                                                                                                                                                           and the sale's order of each refund that names no line; a refusal with
     *                                                                                                                                                                                           code `unavailable` where a refund or a return order could not be read.
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     * @throws PluginNonsense When a payment lists a refund by an id not of Square's form.
     */
    private function givenBackOfPayments(array $payments, array $orders, string $location, SquareSettings $settings): array|Refusal
    {
        /** @var array<string, array<string, array{sale: string, at: int, id: string, amount: ?Money}>> $byReturn Each return order's refunds, by its payment's id, by the return order's id. */
        $byReturn = [];
        $unitemized = [];
        foreach ($payments as $payment) {
            $sale = SquareTerms::filled($payment->getOrderId());
            $paymentId = SquareTerms::filled($payment->getId());
            if ($sale === null || $paymentId === null || (($orders[$sale]['tax']->amount ?? 0) <= 0 && ($orders[$sale]['lines'] ?? []) === [])) {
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
                if (in_array($refund->getStatus(), ['FAILED', 'REJECTED'], true)) {
                    continue;
                }
                $owner = SquareTerms::filled($refund->getPaymentId());
                $owner = SquareTerms::isId($owner) ? (string) $owner : $paymentId;
                $order = SquareTerms::filled($refund->getOrderId());
                if ($order === null) {
                    $unitemized[] = $sale;

                    continue;
                }
                $at = SquareTerms::time($refund->getCreatedAt())?->getTimestamp() ?? PHP_INT_MAX;
                $amount = SquareTerms::moneyOf($refund->getAmountMoney());
                $before = $byReturn[$order][$owner] ?? null;
                if ($before !== null) {
                    $first = [$before['at'], $before['id']] <=> [$at, $refundId];
                    $at = $first <= 0 ? $before['at'] : $at;
                    $refundId = $first <= 0 ? $before['id'] : $refundId;
                    $amount = $amount === null || $before['amount'] === null || $amount->currency !== $before['amount']->currency ? null : $amount->plus($before['amount']);
                }
                $byReturn[$order][$owner] = ['sale' => $sale, 'at' => $at, 'id' => (string) $refundId, 'amount' => $amount];
            }
        }
        $returns = [];
        foreach (array_chunk(array_keys($byReturn), self::ORDER_BATCH) as $ids) {
            $read = $this->ordersOf(array_map('strval', $ids), $location, $settings, 'reading the refunds\' return orders');
            if ($read instanceof Refusal) {
                return $read;
            }
            foreach ($read as $order) {
                $id = SquareTerms::filled($order->getId());
                if ($id === null || ! isset($byReturn[$id])) {
                    continue;
                }
                $tax = SquareTerms::moneyOf($order->getReturnAmounts()?->getTaxMoney());
                $lines = [];
                $listed = 0;
                if ($settings->donationCatalogIds !== []) {
                    foreach ($order->getReturns() ?? [] as $return) {
                        foreach ($return->getReturnLineItems() ?? [] as $line) {
                            $listed++;
                            $given = self::line($line->getCatalogObjectId(), $line->getTotalMoney());
                            if ($given !== null) {
                                $lines[] = $given;
                            }
                        }
                    }
                }
                $refunds = [];
                foreach ($byReturn[$id] as $owner => $refund) {
                    if ($settings->donationCatalogIds !== [] && $listed === 0) {
                        $unitemized[] = $refund['sale'];
                    }
                    $refunds[(string) $owner] = ['at' => $refund['at'], 'id' => $refund['id'], 'amount' => $refund['amount']];
                }
                $returns[$id] = ['tax' => $tax !== null && $tax->amount > 0 ? $tax : null, 'lines' => $lines, 'refunds' => $refunds];
            }
        }

        return [$returns, $unitemized];
    }

    /**
     * One warning for a read in which refunds that name no line given back touch orders that hold a
     * donation, since nothing of their donation is counted as given back. It names how many, and
     * nothing of a customer and no amount.
     *
     * @param  list<string>  $unitemized  The sale's order of each refund that names no line given back.
     * @param  array<string, array{tax: ?Money, tenders: list<array{0: string, 1: int}>, lines: list<array{0: string, 1: Money}>}>  $orders  What each sale's order says, by its id.
     * @param  array<string, true>  $donations  The catalogue variations that are donations, by their ids.
     */
    private function warnOfUnitemized(array $unitemized, array $orders, array $donations): void
    {
        $touching = count(array_filter($unitemized, static fn (string $sale): bool => self::donationOf($orders[$sale]['lines'] ?? [], $donations) !== null));
        if ($touching > 0) {
            $this->log->warning('Refunds of register sales that hold a donation name no line given back, so nothing of their donation is read as given back.', ['refunds' => $touching]);
        }
    }

    /**
     * An order's line, or a return order's, as it is kept for its donation: the catalogue variation it
     * names and its total; null for a line that names none, such as a custom amount, or carries no total
     * of nothing or more.
     *
     * @param  ?string  $variation  The line's `catalog_object_id`.
     * @param  ?SquareMoney  $total  The line's `total_money`.
     * @return ?array{0: string, 1: Money}
     */
    private static function line(?string $variation, ?SquareMoney $total): ?array
    {
        $variation = SquareTerms::filled($variation);
        $money = SquareTerms::moneyOf($total);
        if (! SquareTerms::isId($variation) || $money === null || $money->amount < 0) {
            return null;
        }

        return [(string) $variation, $money];
    }

    /**
     * The catalogue variations of the orders' lines and the lines given back that are donations, by their
     * ids: each variation is read with its item, in one call of the catalogue's batch read for each
     * thousand, and is a donation where the settings name its item, one of the item's categories, its
     * reporting category, or the category the item names in the field Square deprecated for the
     * categories. Nothing is read where the settings name no donation, or no line names a variation.
     * A variation deleted since its sale is read too, so a sale of an item taken off the catalogue later
     * is still read as it was; that Square answers a deleted variation with its item is to confirm.
     *
     * @param  array<string, array{tax: ?Money, tenders: list<array{0: string, 1: int}>, lines: list<array{0: string, 1: Money}>}>  $orders  What each sale's order says, by its id.
     * @param  array<string, array{tax: ?Money, lines: list<array{0: string, 1: Money}>, refunds: array<string, array{at: int, id: string, amount: ?Money}>}>  $returned  Each return order read, by its id.
     * @param  SquareSettings  $settings  The settings.
     * @return array<string, true>|Refusal A refusal with code `unavailable` where the catalogue could not be read.
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     */
    private function donationVariations(array $orders, array $returned, SquareSettings $settings): array|Refusal
    {
        if ($settings->donationCatalogIds === []) {
            return [];
        }
        $variations = [];
        foreach ([...array_column($orders, 'lines'), ...array_column($returned, 'lines')] as $lines) {
            foreach ($lines as [$variation]) {
                $variations[$variation] = true;
            }
        }
        $named = array_fill_keys($settings->donationCatalogIds, true);
        $donations = [];
        foreach (array_chunk(array_map('strval', array_keys($variations)), self::CATALOGUE_BATCH) as $ids) {
            $asked = new BatchGetCatalogObjectsRequest(['objectIds' => $ids, 'includeRelatedObjects' => true, 'includeDeletedObjects' => true]);
            $answer = $this->sdk->call($settings, 'catalog', false, static fn (SquareClient $square): BatchGetCatalogObjectsResponse => $square->catalog->batchGet($asked));
            if ($answer instanceof Refusal) {
                return $answer;
            }
            if ($answer instanceof SquareApiException) {
                return self::refused('reading the catalogue items of the register\'s sales', $answer);
            }
            $read = [...($answer->getObjects() ?? []), ...($answer->getRelatedObjects() ?? [])];
            $itemNames = self::itemNames($read);
            foreach ($read as $object) {
                if (! $object->isItemVariation()) {
                    continue;
                }
                $variation = $object->asItemVariation();
                $item = SquareTerms::filled($variation->getItemVariationData()?->getItemId());
                $names = $item === null ? [] : [$item, ...($itemNames[$item] ?? [])];
                if (isset($variations[$variation->getId()]) && array_intersect_key($named, array_fill_keys($names, true)) !== []) {
                    $donations[$variation->getId()] = true;
                }
            }
        }

        return $donations;
    }

    /**
     * The categories each catalogue item read names, by the item's id: its categories, its reporting
     * category, and the category of the field Square deprecated for the categories.
     *
     * @param  array<CatalogObject>  $objects  The catalogue objects read.
     * @return array<string, list<string>>
     */
    private static function itemNames(array $objects): array
    {
        $items = [];
        foreach ($objects as $object) {
            if (! $object->isItem()) {
                continue;
            }
            $item = $object->asItem();
            $data = $item->getItemData();
            $categories = array_map(static fn (CatalogObjectCategory $category): ?string => $category->getId(), $data?->getCategories() ?? []);
            $categories[] = $data?->getReportingCategory()?->getId();
            $categories[] = $data?->getCategoryId();
            $items[$item->getId()] = array_values(array_filter(array_map(SquareTerms::filled(...), $categories), static fn (?string $id): bool => $id !== null));
        }

        return $items;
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
            if ($customer !== null && ! self::isAddress(SquareTerms::filled($payment->getBuyerEmailAddress())) && PaymentFields::isProviderReference($customer)) {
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
        return new Refusal(RefusalCode::InvalidArgument, 'That page is not one this plugin gave.', 'The cursor is not one this plugin handed back.');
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
