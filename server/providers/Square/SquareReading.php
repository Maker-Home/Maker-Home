<?php

declare(strict_types=1);

namespace Providers\Square;

use App\Contracts\Capabilities\PaymentOutsidePage;
use App\Contracts\Capabilities\PaymentOutsidePayment;
use App\Contracts\Capabilities\PaymentPeriodRequest;
use App\Contracts\Capabilities\PaymentSettlement;
use App\Contracts\Capabilities\PaymentSettlementPage;
use App\Contracts\Capabilities\ProviderFailure;
use App\Contracts\Capabilities\ProviderNonsense;
use App\Contracts\Capabilities\ProviderTimedOut;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Integrations\PaymentFields;
use App\Support\Memberships\Money;
use App\Support\Refusal;

/**
 * What Square reports over a period, read for the core (docs/design.md PAY-51, PAY-61, PAY-62, SEC-45),
 * through its Payouts, Payments, Orders and Locations APIs. It only reads.
 *
 * A payout is read with its entries: what its charges came to is the charges' gross, what it took back
 * the refunds' and the disputes' gross, the fees the entries' fees with any fee Square took from the
 * payout itself, any other entry an adjustment, and what it paid out the payout's own amount, which is
 * below nothing where it took more back than it carried. Only a payout Square says is paid is reported.
 *
 * The payments taken outside are those Square completed at each location the settings name for the
 * register, each with the tax its order collected where it has an order, the name of its location, and
 * its customer and the buyer's email address where Square knows them. A payment this provider's own
 * application made carries the system's reference, so the core reads it in only once; one whose
 * reference Square kept only as its digest is left out, since it is the system's own and cannot be
 * marked so. The cursor it
 * hands back names the location reached and Square's own cursor there; one it did not give is refused.
 */
final readonly class SquareReading
{
    /** The most payouts read for one page, since each is read with its entries. */
    private const int PAYOUTS_PER_PAGE = 20;

    /** The entries of a payout that take back money of earlier charges. */
    private const array RETURNS = ['REFUND', 'DISPUTE', 'OPEN_DISPUTE'];

    /** The most pages of entries read for one payout. */
    private const int ENTRY_PAGES = 50;

    /**
     * @param  SquareApi  $api  Square's API.
     */
    public function __construct(private SquareApi $api) {}

    /**
     * One page of the payouts paid over a period.
     *
     * @param  PaymentPeriodRequest  $request  The period and the page.
     * @param  SquareSettings  $settings  The settings.
     * @return PaymentSettlementPage|Refusal A refusal with code `malformed` for a cursor it did not give;
     *                                       `unavailable` for settings that are not complete, Square
     *                                       refusing the call, or a payout that does not add up.
     *
     * @throws ProviderTimedOut When Square cannot be reached in time.
     * @throws ProviderFailure When its answer is cut off past the size limit.
     * @throws ProviderNonsense When an answer is not of the form Square documents.
     */
    public function settlements(PaymentPeriodRequest $request, SquareSettings $settings): PaymentSettlementPage|Refusal
    {
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return $refused;
        }
        $cursor = $request->page->cursor;
        if ($cursor !== null && preg_match('/^[A-Za-z0-9+\/=_:.-]{1,2000}$/', $cursor) !== 1) {
            return self::cursorRefused();
        }
        $answer = $this->api->get('payouts', array_filter([
            'location_id' => (string) $settings->locationId,
            'begin_time' => SquareTerms::timeText($request->from),
            'end_time' => SquareTerms::timeText($request->until),
            'sort_order' => 'ASC',
            'limit' => min($request->page->limit, self::PAYOUTS_PER_PAGE),
            'cursor' => $cursor,
        ], static fn (string|int|null $value): bool => $value !== null), (string) $settings->accessToken, $settings->sandbox);
        if ($answer instanceof Refusal) {
            return $answer;
        }
        if (! $answer->succeeded()) {
            return $cursor !== null && $answer->status === 400 ? self::cursorRefused() : self::refused('listing the payouts', $answer);
        }
        $settlements = [];
        foreach (is_array($answer->body['payouts'] ?? null) ? $answer->body['payouts'] : [] as $payout) {
            if (! is_array($payout) || SquareTerms::text($payout, 'status') !== 'PAID') {
                continue;
            }
            $settlement = $this->settlement($payout, $settings);
            if ($settlement instanceof Refusal) {
                return $settlement;
            }
            $settlements[] = $settlement;
        }

        return new PaymentSettlementPage($settlements, SquareTerms::text($answer->body, 'cursor'));
    }

    /**
     * One page of the payments taken at the register's locations over a period.
     *
     * @param  PaymentPeriodRequest  $request  The period and the page.
     * @param  SquareSettings  $settings  The settings.
     * @return PaymentOutsidePage|Refusal A refusal with code `malformed` for a cursor it did not give;
     *                                    `unavailable` for settings that are not complete or Square refusing the call.
     *
     * @throws ProviderTimedOut When Square cannot be reached in time.
     * @throws ProviderFailure When its answer is cut off past the size limit.
     * @throws ProviderNonsense When an answer is not of the form Square documents.
     */
    public function outsidePayments(PaymentPeriodRequest $request, SquareSettings $settings): PaymentOutsidePage|Refusal
    {
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return $refused;
        }
        $locations = $settings->readLocations();
        $place = self::place($request->page->cursor, count($locations));
        if ($place === null) {
            return self::cursorRefused();
        }
        [$index, $squareCursor] = $place;
        $answer = $this->api->get('payments', array_filter([
            'location_id' => $locations[$index],
            'begin_time' => SquareTerms::timeText($request->from),
            'end_time' => SquareTerms::timeText($request->until),
            'sort_order' => 'ASC',
            'limit' => min($request->page->limit, 100),
            'cursor' => $squareCursor,
        ], static fn (string|int|null $value): bool => $value !== null), (string) $settings->accessToken, $settings->sandbox);
        if ($answer instanceof Refusal) {
            return $answer;
        }
        if (! $answer->succeeded()) {
            return self::refused('listing the payments', $answer);
        }
        $completed = array_values(array_filter(
            is_array($answer->body['payments'] ?? null) ? $answer->body['payments'] : [],
            static fn (mixed $payment): bool => is_array($payment) && SquareTerms::text($payment, 'status') === 'COMPLETED'
                && (! SquareTerms::ownPayment($payment, $settings->applicationId) || SquareTerms::ownReference($payment, $settings->applicationId) !== null),
        ));
        /** @var list<array<array-key, mixed>> $completed */
        $taxes = $this->taxes($completed, $locations[$index], $settings);
        $names = $this->locationNames($settings);
        if ($taxes instanceof Refusal || $names instanceof Refusal) {
            return $taxes instanceof Refusal ? $taxes : $names;
        }
        $payments = [];
        foreach ($completed as $payment) {
            $payments[] = $this->outsidePayment($payment, $taxes, $names, $settings);
        }
        $next = SquareTerms::text($answer->body, 'cursor');
        $nextCursor = match (true) {
            $next !== null => self::cursor($index, $next),
            $index + 1 < count($locations) => self::cursor($index + 1, null),
            default => null,
        };

        return new PaymentOutsidePage($payments, $nextCursor);
    }

    /**
     * A payout with its entries, as a settlement.
     *
     * @param  array<array-key, mixed>  $payout  The payout.
     * @param  SquareSettings  $settings  The settings.
     *
     * @throws ProviderTimedOut When Square cannot be reached in time.
     * @throws ProviderFailure When its answer is cut off past the size limit.
     * @throws ProviderNonsense When the payout is not of the form Square documents.
     */
    private function settlement(array $payout, SquareSettings $settings): PaymentSettlement|Refusal
    {
        $id = SquareTerms::text($payout, 'id');
        $net = SquareTerms::money($payout['amount_money'] ?? null);
        $at = SquareTerms::time($payout['updated_at'] ?? null) ?? SquareTerms::time($payout['created_at'] ?? null);
        if ($id === null || $net === null || $at === null) {
            throw new ProviderNonsense('Square\'s payout does not carry its id, its amount and when it was made.');
        }
        $sums = ['charged' => 0, 'returned' => 0, 'fees' => 0, 'adjusted' => 0];
        $charges = [];
        $query = ['limit' => 100];
        for ($page = 0; $page < self::ENTRY_PAGES; $page++) {
            $answer = $this->api->get(SquareApi::path('payouts', $id, 'payout-entries'), $query, (string) $settings->accessToken, $settings->sandbox);
            if ($answer instanceof Refusal) {
                return $answer;
            }
            if (! $answer->succeeded()) {
                return self::refused('listing a payout\'s entries', $answer);
            }
            foreach (is_array($answer->body['payout_entries'] ?? null) ? $answer->body['payout_entries'] : [] as $entry) {
                if (! is_array($entry)) {
                    throw new ProviderNonsense('Square\'s payout entry is not an object.');
                }
                $sums = self::summed($sums, $entry, $net->currency);
                $payment = SquareTerms::text(SquareTerms::part($entry, 'type_charge_details'), 'payment_id');
                if (SquareTerms::text($entry, 'type') === 'CHARGE' && $payment !== null && PaymentFields::isProviderReference($payment)) {
                    $charges[] = $payment;
                }
            }
            $cursor = SquareTerms::text($answer->body, 'cursor');
            if ($cursor === null) {
                return self::settled($id, $at, $net, $sums, array_values(array_unique($charges)));
            }
            $query['cursor'] = $cursor;
        }

        return new Refusal(RefusalCode::Unavailable, "Square's payout {$id} has more entries than one read takes.", 'A payout is read with at most '.self::ENTRY_PAGES.' pages of entries.');
    }

    /**
     * The sums of a payout's entries with one more entry added: a charge's gross to what was charged, a
     * refund's or a dispute's gross taken back to what was returned, every entry's fee to the fees, and
     * the gross of any other entry, such as a hold or a reserve released, to the adjustments.
     *
     * @param  array{charged: int, returned: int, fees: int, adjusted: int}  $sums  The sums so far.
     * @param  array<array-key, mixed>  $entry  The entry, as Square gives it.
     * @param  string  $currency  The payout's currency.
     * @return array{charged: int, returned: int, fees: int, adjusted: int}
     *
     * @throws ProviderNonsense When the entry does not carry its gross amount in the payout's currency.
     */
    private static function summed(array $sums, array $entry, string $currency): array
    {
        $gross = SquareTerms::money($entry['gross_amount_money'] ?? null);
        $fee = SquareTerms::money($entry['fee_amount_money'] ?? null);
        if ($gross === null || $gross->currency !== $currency || ($fee !== null && $fee->currency !== $currency)) {
            throw new ProviderNonsense('Square\'s payout entry does not carry its gross amount in the payout\'s currency.');
        }
        $type = SquareTerms::text($entry, 'type');
        if ($type === 'CHARGE' && $gross->amount >= 0) {
            $sums['charged'] += $gross->amount;
        } elseif (in_array($type, self::RETURNS, true) && $gross->amount <= 0) {
            $sums['returned'] -= $gross->amount;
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
     * @throws ProviderNonsense When it does not add up.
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
     * A completed payment as one taken outside.
     *
     * @param  array<array-key, mixed>  $payment  The payment.
     * @param  array<string, Money>  $taxes  The tax of each order, by its id.
     * @param  array<string, string>  $names  Each location's name, by its id.
     * @param  SquareSettings  $settings  The settings.
     *
     * @throws ProviderNonsense When the payment is not of the form Square documents.
     */
    private function outsidePayment(array $payment, array $taxes, array $names, SquareSettings $settings): PaymentOutsidePayment
    {
        $id = SquareTerms::text($payment, 'id');
        $amount = SquareTerms::money($payment['total_money'] ?? null) ?? SquareTerms::money($payment['amount_money'] ?? null);
        $at = SquareTerms::time($payment['created_at'] ?? null);
        if ($id === null || $amount === null || $at === null) {
            throw new ProviderNonsense('Square\'s payment does not carry its id, its amount and when it was made.');
        }
        $order = SquareTerms::text($payment, 'order_id');
        $tax = $order === null ? null : ($taxes[$order] ?? null);
        $location = SquareTerms::text($payment, 'location_id');
        $email = SquareTerms::text($payment, 'buyer_email_address');
        $customer = SquareTerms::text($payment, 'customer_id');

        return new PaymentOutsidePayment(
            $id,
            SquareTerms::ownReference($payment, $settings->applicationId),
            $amount,
            $tax !== null && $tax->currency === $amount->currency ? $tax : null,
            $at,
            $location === null ? null : mb_substr($names[$location] ?? $location, 0, PaymentFields::WORDS_MAX_LENGTH),
            $email !== null && mb_strlen($email) <= PaymentFields::WORDS_MAX_LENGTH && filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : null,
            $customer !== null && PaymentFields::isProviderReference($customer) ? $customer : null,
        );
    }

    /**
     * The tax each payment's order collected, read in one call.
     *
     * @param  list<array<array-key, mixed>>  $payments  The payments.
     * @param  string  $location  Their location.
     * @param  SquareSettings  $settings  The settings.
     * @return array<string, Money>|Refusal By the order's id.
     *
     * @throws ProviderTimedOut When Square cannot be reached in time.
     * @throws ProviderFailure When its answer is cut off past the size limit.
     */
    private function taxes(array $payments, string $location, SquareSettings $settings): array|Refusal
    {
        $orders = array_values(array_unique(array_filter(array_map(static fn (array $payment): ?string => SquareTerms::text($payment, 'order_id'), $payments))));
        if ($orders === []) {
            return [];
        }
        $answer = $this->api->post(SquareApi::path('orders', 'batch-retrieve'), ['location_id' => $location, 'order_ids' => $orders], (string) $settings->accessToken, $settings->sandbox, false);
        if ($answer instanceof Refusal) {
            return $answer;
        }
        if (! $answer->succeeded()) {
            return self::refused('reading the payments\' orders', $answer);
        }
        $taxes = [];
        foreach (is_array($answer->body['orders'] ?? null) ? $answer->body['orders'] : [] as $order) {
            $id = is_array($order) ? SquareTerms::text($order, 'id') : null;
            $tax = is_array($order) ? SquareTerms::money($order['total_tax_money'] ?? null) : null;
            if ($id !== null && $tax !== null && $tax->amount >= 0) {
                $taxes[$id] = $tax;
            }
        }

        return $taxes;
    }

    /**
     * The name of each of the seller's locations.
     *
     * @param  SquareSettings  $settings  The settings.
     * @return array<string, string>|Refusal By the location's id.
     *
     * @throws ProviderTimedOut When Square cannot be reached in time.
     * @throws ProviderFailure When its answer is cut off past the size limit.
     */
    private function locationNames(SquareSettings $settings): array|Refusal
    {
        $answer = $this->api->get('locations', [], (string) $settings->accessToken, $settings->sandbox);
        if ($answer instanceof Refusal) {
            return $answer;
        }
        if (! $answer->succeeded()) {
            return self::refused('listing the locations', $answer);
        }
        $names = [];
        foreach (is_array($answer->body['locations'] ?? null) ? $answer->body['locations'] : [] as $location) {
            $id = is_array($location) ? SquareTerms::text($location, 'id') : null;
            $name = is_array($location) ? SquareTerms::text($location, 'name') : null;
            if ($id !== null && $name !== null && PaymentFields::isWords($name)) {
                $names[$id] = $name;
            }
        }

        return $names;
    }

    /**
     * The cursor of a page: the location reached and Square's own cursor there.
     *
     * @param  int  $index  The location's place in the list.
     * @param  ?string  $squareCursor  Square's cursor; null for the location's first page.
     */
    private static function cursor(int $index, ?string $squareCursor): string
    {
        return rtrim(strtr(base64_encode((string) json_encode(['l' => $index, 'c' => $squareCursor])), '+/', '-_'), '=');
    }

    /**
     * Where a cursor says to start; null for a cursor this provider did not give.
     *
     * @param  ?string  $cursor  The cursor; null for the first page.
     * @param  int  $locations  How many locations are read.
     * @return ?array{0: int, 1: ?string}
     */
    private static function place(?string $cursor, int $locations): ?array
    {
        if ($locations === 0) {
            return null;
        }
        if ($cursor === null) {
            return [0, null];
        }
        $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);
        $data = $decoded === false ? null : json_decode($decoded, true, 4);
        if (! is_array($data) || ! is_int($data['l'] ?? null) || $data['l'] < 0 || $data['l'] >= $locations) {
            return null;
        }
        $square = $data['c'] ?? null;

        return $square === null || (is_string($square) && $square !== '') ? [$data['l'], $square] : null;
    }

    /**
     * The refusal of a cursor this provider did not give.
     */
    private static function cursorRefused(): Refusal
    {
        return new Refusal(RefusalCode::Malformed, 'That page is not one this provider gave.', 'The cursor is not one this provider handed back.');
    }

    /**
     * The refusal of a call Square refused.
     *
     * @param  string  $what  What was asked, for the message.
     * @param  SquareAnswer  $answer  Square's answer.
     */
    private static function refused(string $what, SquareAnswer $answer): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, "Square refused {$what} ({$answer->describe()}).", 'The outside system refused the call.');
    }
}
