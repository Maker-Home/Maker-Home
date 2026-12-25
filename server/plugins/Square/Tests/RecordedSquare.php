<?php

declare(strict_types=1);

namespace Plugins\Square\Tests;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Plugins\Square\SquareSdk;
use Plugins\Square\SquareTerms;
use Psr\Http\Message\ResponseInterface;
use Tests\Support\Integrations\MovingClock;

/**
 * Square's API as its sandbox answered it, field for field, every id and value made up, faked in
 * Laravel's HTTP client.
 *
 * It answers Payments (create, get, list by the time made or the time changed), Customers
 * (create, get, delete, bulk retrieve, search by reference), Cards (create, list, disable), Refunds
 * (refund, get), Locations (get, list), Orders (batch retrieve) and Payouts (list, entries). A payment
 * lists the ids of its refunds in `refund_ids`, and a refund keeps the `reason` it was asked with and has
 * a return order of its own, which holds what it gave back and names the sale's order, left as it was.
 * Every answer names, in its `Square-Version` header, the version the request asked for. Each call that
 * acts takes an `idempotency_key`: the same key with the same body answers what the first did, and with
 * another body `IDEMPOTENCY_KEY_REUSED`, or for a refund `CONFLICTING_PARAMETERS`, until it forgets its
 * keys, as Square states no time it keeps one. A single-use token is used once, and again it is
 * `CARD_TOKEN_USED`; a payment a card was saved from is used once, and again it is `SOURCE_USED`. A card
 * on file it does not hold, or has disabled, is 404 `NOT_FOUND` naming `source_id`; one whose customer
 * was deleted, which stays enabled, is 404 `NOT_FOUND` naming no field; a location it does not take
 * payments at is 400 `BAD_REQUEST` naming `location_id`. A refused card is answered 400 with an error of
 * category `PAYMENT_METHOD_ERROR` beside the failed payment, or, told to, with the errors alone; the
 * failed payment is kept and listed either way. A card it will not save is 400 `INVALID_CARD_DATA` naming
 * `source_id`. A refund gives back no more than is left of its payment, and one past that is 400
 * `REFUND_AMOUNT_INVALID` of category `REFUND_ERROR`. A cursor it did not give is 400 `BAD_REQUEST`
 * naming `cursor`. A token it did not issue is 401 `UNAUTHORIZED`; over the limit it answers 429; told to
 * fail, it answers 500, for every call or for the calls of one endpoint. Told to, it acts on the next call
 * of an endpoint and then gives no answer, as a connection lost on the way back, on that call's retry
 * too, or acts and answers 200
 * with an empty body. Every request is kept, and nothing leaves the process.
 * Two things the sandbox does are not done here, since the suite every payment plugin is held to reads
 * a charge and a refund at once: the list of payments shows a payment only some seconds after it was
 * made, and a refund is answered `PENDING` and completes seconds later. The plugin's own answer to the
 * first is tested by moving the clock, and the second by a token that leaves refunds pending.
 * The single-use tokens of a test are `cnon:<word>-<anything>`, the word choosing the payment's end:
 * `ok`, `pending`, or a failure reason (`tryAgainLater` is `INSUFFICIENT_FUNDS`, `neverWorks`
 * `CARD_NOT_SUPPORTED`, `payerMustAct` `CVV_FAILURE`, `providerFault` `PAYMENT_LIMIT_EXCEEDED`); a token
 * `cnon:later_<word>-<anything>` saves a card whose later payments end as the word chooses; and a token
 * `cnon:refunds_<word>-<anything>` completes a payment whose refunds end as the word chooses, `pending`
 * or a failure reason, Square then failing them.
 */
final class RecordedSquare
{
    /** The access token the seller's account issued. */
    public const string TOKEN = 'EAAAl1SquareTestAccessTokenForTheRecordedAccount0123456789';

    /** The application the plugin's payments are made under. */
    public const string APPLICATION_ID = 'sq0idp-RecordedApplication01';

    /** The register's application, which takes the sales at the front desk. */
    public const string REGISTER_APPLICATION_ID = 'sq0idp-RegisterApplication99';

    /** The application of Square's own that takes the payments made on the seller's invoices. */
    public const string INVOICES_APPLICATION_ID = 'sq0idp-InvoicesApplication77';

    /** The location online payments are taken at. */
    public const string LOCATION = 'LMAIN0001ONLINE';

    /** The front desk's location, with its register. */
    public const string REGISTER_LOCATION = 'LDESK002REGISTER';

    /** The codes each failure word is declined with. */
    private const array DECLINES = ['tryAgainLater' => 'INSUFFICIENT_FUNDS', 'neverWorks' => 'CARD_NOT_SUPPORTED', 'payerMustAct' => 'CVV_FAILURE', 'providerFault' => 'PAYMENT_LIMIT_EXCEEDED'];

    /** The HTTP client, faked. */
    public readonly Factory $http;

    /** Whether every request is answered over the limit. */
    public bool $overLimit = false;

    /** Whether every request is answered with Square's own failure, 500. */
    public bool $failing = false;

    /** @var list<string> The endpoints, each its method and path such as `POST cards`, answered with Square's own failure, 500. */
    public array $failingOn = [];

    /**
     * @var list<string> The endpoints whose next call is acted on and given no answer, each once: on
     *                   every try of it, as Square's SDK retries a request that got no answer.
     */
    public array $losesNext = [];

    /** @var array<string, int> The tries still to be lost of a call whose answer is lost, by its endpoint. */
    private array $losing = [];

    /** @var list<string> The endpoints whose next call is acted on and answered 200 with an empty body, each once. */
    public array $answersBare = [];

    /** Whether a declined payment is answered with the errors alone, and no payment beside them. */
    public bool $declinesBare = false;

    /** @var array<string, string> The customers, by id, each with its email address or none. */
    public array $customers = [];

    /** @var array<string, string> The reference each customer was made with, by its id. */
    private array $customerReferences = [];

    /** @var array<string, array<string, mixed>> The payments, by id, in the order they were made. */
    public array $payments = [];

    /** @var array<string, array<string, mixed>> The cards on file, by id. */
    public array $cards = [];

    /** @var array<string, array<string, mixed>> The orders, by id. */
    private array $orders = [];

    /** @var array<string, array<string, mixed>> The catalogue's items and their variations, by id, as its Catalog API writes them. */
    private array $catalogue = [];

    /** @var array<string, string> How each card's later payments end, by its id. */
    private array $later = [];

    /** @var array<string, array{0: string, 1: array{0: array<string, mixed>, 1: int}}> What each call under a key answered, with the body it was asked with. */
    private array $keys = [];

    /** @var array<string, true> The single-use tokens used. */
    private array $used = [];

    /** @var array<string, int> How many times money was taken under each reference. */
    private array $taken = [];

    /** @var array<string, string> How each payment's refunds end, by its id, where they do not complete. */
    private array $refundsEnd = [];

    /** @var array<string, int> What was given back of each payment, by its id. */
    private array $refunded = [];

    /** @var array<string, array<string, mixed>> The refunds, by id. */
    public array $refunds = [];

    /** @var array<string, int> How many times money was given back, or began to be, under each refund's reference. */
    private array $givenBack = [];

    /** @var list<array<string, mixed>> The payouts. */
    private array $payouts = [];

    /** @var array<string, list<array<string, mixed>>> Each payout's entries, by its id. */
    private array $entries = [];

    /** How many ids it has made. */
    private int $made = 0;

    /**
     * Fake the client.
     *
     * @param  MovingClock  $clock  The time its answers say, which a busy location moves on.
     */
    public function __construct(private readonly MovingClock $clock)
    {
        $this->http = new Factory;
        $this->http->fake(fn (Request $request): mixed => $this->respond($request));
    }

    /**
     * Every request made, in order.
     *
     * @return list<Request>
     */
    public function requests(): array
    {
        return array_values(array_map(static fn (array $pair): Request => $pair[0], $this->http->recorded()->all()));
    }

    /**
     * The requests to one endpoint, by method and path under /v2/.
     *
     * @param  string  $method  The method.
     * @param  string  $path  The path.
     * @return list<Request>
     */
    public function requestsTo(string $method, string $path): array
    {
        return array_values(array_filter($this->requests(), static fn (Request $request): bool => $request->method() === $method && self::pathOf($request) === $path));
    }

    /**
     * How many times money was taken under a reference.
     *
     * @param  string  $reference  The reference.
     */
    public function timesTaken(string $reference): int
    {
        return $this->taken[$reference] ?? 0;
    }

    /**
     * How many times money was given back, or began to be, under a refund's reference, which the
     * plugin writes in the refund's reason.
     *
     * @param  string  $reference  The refund's reference.
     */
    public function timesGivenBack(string $reference): int
    {
        return $this->givenBack[$reference] ?? 0;
    }

    /**
     * Settle a refund that was pending, as Square does later.
     *
     * @param  string  $id  The refund's id.
     * @param  string  $status  Its new status, such as COMPLETED.
     */
    public function settleRefund(string $id, string $status): void
    {
        $this->refunds[$id]['status'] = $status;
        $this->refunds[$id]['updated_at'] = self::time($this->clock->now());
    }

    /**
     * Forget every idempotency key, as Square may once it has let one go: a repeat is then asked anew.
     */
    public function forgetKeys(): void
    {
        $this->keys = [];
    }

    /**
     * A sale rung up at the front desk's register, by its own application: it carries no reference of the
     * system's, and its order collected tax.
     *
     * @param  int  $amount  What was taken, tax included, in cents.
     * @param  int  $tax  The tax its order collected, in cents.
     * @param  ?string  $customerId  Its customer, where the register knew one.
     * @param  ?string  $email  The buyer's email address, where given.
     * @return string The payment's id.
     */
    public function registerSale(int $amount, int $tax, ?string $customerId = null, ?string $email = null): string
    {
        return $this->registerSaleInParts([$amount], $tax, $customerId, $email)[0];
    }

    /**
     * A sale rung up at the register and paid in parts, one payment for each, all of one order whose tenders
     * name them in turn.
     *
     * @param  list<int>  $amounts  What each payment took, tax included, in cents.
     * @param  int  $tax  The tax the order collected, in cents.
     * @param  ?string  $customerId  The customer, where the register knew one.
     * @param  ?string  $email  The buyer's email address, where given.
     * @param  list<array{0: ?string, 1: int}>  $lines  The order's lines, each the catalogue variation it
     *                                                  names (none for a custom amount) and its total in cents.
     * @return list<string> The payments' ids.
     */
    public function registerSaleInParts(array $amounts, int $tax, ?string $customerId = null, ?string $email = null, array $lines = []): array
    {
        return $this->paidInParts($amounts, $tax, $customerId, $email, $lines, self::REGISTER_APPLICATION_ID, 'SQUARE_POS');
    }

    /**
     * A payment made on one of the seller's Square invoices, sent from the register's location, in one
     * payment of the invoice's order, which collected tax. Square's own invoices application took it.
     *
     * @param  int  $amount  What was taken, tax included, in cents.
     * @param  int  $tax  The tax the invoice's order collected, in cents.
     * @param  ?string  $customerId  The invoice's customer.
     * @return string The payment's id.
     */
    public function invoicePaid(int $amount, int $tax, ?string $customerId = null): string
    {
        return $this->paidInParts([$amount], $tax, $customerId, null, [], self::INVOICES_APPLICATION_ID, 'INVOICES')[0];
    }

    /**
     * A sale at the register's location, in one payment, which collected tax, that Square answers with no
     * `application_details`, as it may for a payment no application of Square's names.
     *
     * @param  int  $amount  What was taken, tax included, in cents.
     * @param  int  $tax  The tax the order collected, in cents.
     * @return string The payment's id.
     */
    public function saleWithoutApplicationDetails(int $amount, int $tax): string
    {
        $id = $this->registerSale($amount, $tax);
        unset($this->payments[$id]['application_details']);

        return $id;
    }

    /**
     * Payments at the register's location, one for each part, all of one order whose tenders name them in
     * turn, made through a product of Square's.
     *
     * @param  list<int>  $amounts  What each payment took, tax included, in cents.
     * @param  int  $tax  The tax the order collected, in cents.
     * @param  ?string  $customerId  The customer, where one is known.
     * @param  ?string  $email  The buyer's email address, where given.
     * @param  list<array{0: ?string, 1: int}>  $lines  The order's lines, each the catalogue variation it
     *                                                  names (none for a custom amount) and its total in cents.
     * @param  string  $application  The application that took them.
     * @param  string  $product  The product of Square's they were made through.
     * @return list<string> The payments' ids.
     */
    private function paidInParts(array $amounts, int $tax, ?string $customerId, ?string $email, array $lines, string $application, string $product): array
    {
        $order = $this->id('ORD');
        $ids = [];
        $tenders = [];
        foreach ($amounts as $amount) {
            $payment = $this->payment(self::REGISTER_LOCATION, $amount, 'COMPLETED', null, $customerId, null, $order, $application, $product);
            if ($email !== null) {
                $payment['buyer_email_address'] = $email;
                $this->payments[(string) $payment['id']] = $payment;
            }
            $ids[] = (string) $payment['id'];
            $tenders[] = ['id' => $this->id('TND'), 'payment_id' => $payment['id'], 'amount_money' => self::money($amount), 'type' => 'CARD'];
        }
        $total = array_sum($amounts);
        $this->orders[$order] = array_filter(['id' => $order, 'location_id' => self::REGISTER_LOCATION, 'state' => 'COMPLETED', 'line_items' => $lines === [] ? null : array_map(fn (array $line): array => $this->line($line[0], $line[1], null), $lines), 'total_money' => self::money($total), 'total_tax_money' => self::money($tax), 'net_amounts' => ['total_money' => self::money($total), 'tax_money' => self::money($tax)], 'tenders' => $tenders], static fn (mixed $value): bool => $value !== null);

        return $ids;
    }

    /**
     * A sale rung up at the register of the lines given, paid in one payment of what they come to.
     *
     * @param  list<array{0: ?string, 1: int}>  $lines  Each line's catalogue variation (none for a custom amount) and total in cents.
     * @param  int  $tax  The tax the order collected, in cents.
     * @return string The payment's id.
     */
    public function registerSaleOfLines(array $lines, int $tax = 0): string
    {
        return $this->registerSaleInParts([array_sum(array_column($lines, 1))], $tax, null, null, $lines)[0];
    }

    /**
     * An item of the seller's catalogue with one variation, as the register sells it.
     *
     * @param  list<string>  $categories  The categories it is in.
     * @param  ?string  $reportingCategory  Its reporting category.
     * @param  ?string  $categoryId  The category of the field Square deprecated for the categories.
     * @return array{0: string, 1: string} The item's id and its variation's.
     */
    public function catalogueItem(array $categories = [], ?string $reportingCategory = null, ?string $categoryId = null): array
    {
        $item = $this->id('ITEM');
        $variation = $this->id('VAR');
        $this->catalogue[$item] = ['type' => 'ITEM', 'id' => $item, 'version' => 1, 'is_deleted' => false, 'present_at_all_locations' => true, 'item_data' => array_filter([
            'name' => 'Sample item',
            'categories' => $categories === [] ? null : array_map(static fn (string $category): array => ['id' => $category, 'ordinal' => 0], $categories),
            'reporting_category' => $reportingCategory === null ? null : ['id' => $reportingCategory, 'ordinal' => 0],
            'category_id' => $categoryId,
            'variations' => [['type' => 'ITEM_VARIATION', 'id' => $variation]],
        ], static fn (mixed $value): bool => $value !== null)];
        $this->catalogue[$variation] = ['type' => 'ITEM_VARIATION', 'id' => $variation, 'version' => 1, 'is_deleted' => false, 'present_at_all_locations' => true, 'item_variation_data' => ['item_id' => $item, 'name' => 'Regular', 'pricing_type' => 'VARIABLE_PRICING']];

        return [$item, $variation];
    }

    /**
     * A new id of a category of the seller's catalogue.
     */
    public function catalogueCategory(): string
    {
        return $this->id('CAT');
    }

    /**
     * An order's line, or a return order's, as the Orders API writes one.
     *
     * @param  ?string  $variation  The catalogue variation it names; none for a custom amount.
     * @param  int  $total  Its total, in cents.
     * @param  ?string  $source  For a line given back, the uid of the sale's line it gives back.
     * @return array<string, mixed>
     */
    private function line(?string $variation, int $total, ?string $source): array
    {
        return array_filter([
            'uid' => $this->id('LINE'),
            'quantity' => '1',
            'name' => $variation === null ? null : 'Sample item',
            'catalog_object_id' => $variation,
            'item_type' => $variation === null ? 'CUSTOM_AMOUNT' : 'ITEM',
            'source_line_item_uid' => $source,
            'base_price_money' => self::money($total),
            'total_money' => self::money($total),
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * The catalogue's batch read: the objects asked for, and the item of each variation among them as a
     * related object where they are asked for.
     *
     * @param  array<array-key, mixed>  $body  The body.
     */
    private function batchCatalogue(array $body): PromiseInterface
    {
        $asked = is_array($body['object_ids'] ?? null) ? $body['object_ids'] : [];
        $objects = array_values(array_filter($this->catalogue, static fn (array $object): bool => in_array($object['id'], $asked, true)));
        $related = [];
        if (($body['include_related_objects'] ?? false) === true) {
            foreach ($objects as $object) {
                $item = $object['item_variation_data']['item_id'] ?? null;
                if (is_string($item) && isset($this->catalogue[$item])) {
                    $related[$item] = $this->catalogue[$item];
                }
            }
        }

        return self::json(array_filter(['objects' => $objects, 'related_objects' => array_values($related)], static fn (array $list): bool => $list !== []));
    }

    /**
     * Give back part of a register sale at the register, as Square records it: the payment's refunded
     * money grows and its time changed moves on, and its order's net tax falls by the tax given back.
     *
     * @param  string  $paymentId  The sale's payment.
     * @param  int  $amount  What was given back, in cents.
     * @param  int  $tax  The tax given back with it, in cents.
     * @param  list<array{0: ?string, 1: int}>  $lines  The lines given back, each the catalogue variation it
     *                                                  names (none for a custom amount) and its total in cents.
     */
    public function refundAtRegister(string $paymentId, int $amount, int $tax, array $lines = []): void
    {
        $refund = $this->refundRecord($paymentId, $amount, $tax, 'COMPLETED', null);
        if ($lines !== []) {
            $returnOrder = (string) $this->refunds[$refund]['order_id'];
            $sold = $this->orders[(string) $this->payments[$paymentId]['order_id']]['line_items'] ?? [];
            $this->orders[$returnOrder]['returns'][0]['return_line_items'] = array_map(function (array $line) use ($sold): array {
                $source = array_values(array_filter(is_array($sold) ? $sold : [], static fn (mixed $was): bool => is_array($was) && ($was['catalog_object_id'] ?? null) === $line[0]))[0]['uid'] ?? null;

                return $this->line($line[0], $line[1], is_string($source) ? $source : null);
            }, $lines);
        }
        $before = $this->payments[$paymentId]['refunded_money']['amount'] ?? 0;
        $this->payments[$paymentId]['refunded_money'] = self::money((is_int($before) ? $before : 0) + $amount);
        $this->payments[$paymentId]['updated_at'] = self::time($this->clock->now());
    }

    /**
     * Give back part of a register sale paid in parts in one return at the register: one return order
     * holds the lines given back, and each payment named is refunded what is given to it, a second
     * apart in the order given, each refund naming that return order.
     *
     * @param  array<string, int>  $amounts  What is given back to each payment, by the payment's id, in cents.
     * @param  list<array{0: ?string, 1: int}>  $lines  The lines given back, each the catalogue variation it
     *                                                  names (none for a custom amount) and its total in cents.
     * @param  int  $tax  The tax the return gave back, in cents.
     */
    public function returnAtRegister(array $amounts, array $lines, int $tax = 0): void
    {
        $shared = null;
        foreach ($amounts as $paymentId => $amount) {
            $paymentId = (string) $paymentId;
            if ($shared !== null) {
                $this->clock->advance(1);
            }
            $this->refundAtRegister($paymentId, $amount, $shared === null ? $tax : 0, $shared === null ? $lines : []);
            $refunds = $this->payments[$paymentId]['refund_ids'];
            $refund = (string) $refunds[array_key_last($refunds)];
            $own = (string) $this->refunds[$refund]['order_id'];
            if ($shared === null) {
                $shared = $own;

                continue;
            }
            $this->orders[$shared]['refunds'][] = $this->orders[$own]['refunds'][0];
            unset($this->orders[$own]);
            $this->refunds[$refund]['order_id'] = $shared;
        }
        if ($shared !== null) {
            $this->orders[$shared]['return_amounts']['total_money'] = self::money(array_sum($amounts));
            $this->orders[$shared]['net_amounts']['total_money'] = self::money(-array_sum($amounts));
        }
    }

    /**
     * Give back part of a register sale by an amount alone, with no return order, as a refund that says
     * nothing of what was returned.
     *
     * @param  string  $paymentId  The sale's payment.
     * @param  int  $amount  What was given back, in cents.
     */
    public function refundWithoutReturnOrder(string $paymentId, int $amount): void
    {
        $this->refundAtRegister($paymentId, $amount, 0);
        $refunds = $this->payments[$paymentId]['refund_ids'];
        $refund = (string) $refunds[array_key_last($refunds)];
        unset($this->orders[(string) $this->refunds[$refund]['order_id']], $this->refunds[$refund]['order_id']);
    }

    /**
     * Keep a refund of a payment as Square keeps one: listed in the payment's `refund_ids`, with a
     * return order of its own that names the sale's order and holds what was given back, its tax among
     * it, and the sale's order left as it was.
     *
     * @param  string  $paymentId  The payment.
     * @param  int  $amount  What is given back, in cents.
     * @param  int  $tax  The tax given back with it, in cents: none for a refund of an amount.
     * @param  string  $status  The refund's status.
     * @param  ?string  $reason  The reason it was asked with.
     * @return string The refund's id.
     */
    private function refundRecord(string $paymentId, int $amount, int $tax, string $status, ?string $reason): string
    {
        $payment = $this->payments[$paymentId];
        $id = $paymentId.'_'.$this->id('R');
        $returnOrder = $this->id('RET');
        $at = self::time($this->clock->now());
        $this->orders[$returnOrder] = ['id' => $returnOrder, 'location_id' => $payment['location_id'], 'state' => 'COMPLETED', 'returns' => [['uid' => $this->id('U'), 'source_order_id' => $payment['order_id']]], 'return_amounts' => ['total_money' => self::money($amount), 'tax_money' => self::money($tax)], 'net_amounts' => ['total_money' => self::money(-$amount), 'tax_money' => self::money(-$tax)], 'refunds' => [['id' => substr($id, strlen($paymentId) + 1), 'location_id' => $payment['location_id'], 'transaction_id' => $payment['order_id'], 'tender_id' => $paymentId, 'created_at' => $at, 'reason' => $reason ?? '', 'amount_money' => self::money($amount), 'status' => 'APPROVED']]];
        $this->refunds[$id] = array_filter(['id' => $id, 'status' => $status, 'amount_money' => self::money($amount), 'payment_id' => $paymentId, 'order_id' => $returnOrder, 'created_at' => $at, 'updated_at' => $at, 'location_id' => $payment['location_id'], 'reason' => $reason, 'destination_type' => 'CARD'], static fn (mixed $value): bool => $value !== null);
        $this->payments[$paymentId]['refund_ids'] = [...(is_array($payment['refund_ids'] ?? null) ? $payment['refund_ids'] : []), $id];

        return $id;
    }

    /**
     * A payment the plugin's own application took at the online location with no reference of the
     * system's, as another tool sharing the application's credentials would make one.
     *
     * @param  int  $amount  What was taken, in cents.
     * @return string The payment's id.
     */
    public function ownPaymentWithoutReference(int $amount): string
    {
        return (string) $this->payment(self::LOCATION, $amount, 'COMPLETED', null, null, null, $this->id('ORD'), self::APPLICATION_ID, 'ECOMMERCE_API')['id'];
    }

    /**
     * Payments the plugin's own application took at the online location under other references, each a
     * second apart, as a busy location takes them.
     *
     * @param  int  $count  How many.
     * @param  int  $apart  The seconds between two.
     */
    public function busy(int $count, int $apart = 1): void
    {
        for ($made = 0; $made < $count; $made++) {
            $this->payment(self::LOCATION, 100, 'COMPLETED', 'busy-'.$this->made, null, null, $this->id('ORD'), self::APPLICATION_ID, 'ECOMMERCE_API');
            $this->clock->advance($apart);
        }
    }

    /**
     * A customer of the seller's directory with an email address, as the register keeps one.
     *
     * @param  string  $email  The address.
     * @return string The customer's id.
     */
    public function customerWithAddress(string $email): string
    {
        $id = $this->id('CUST');
        $this->customers[$id] = $email;

        return $id;
    }

    /**
     * Settle a payout that was on its way, as Square does later.
     *
     * @param  string  $id  The payout's id.
     * @param  string  $status  Its new status, such as PAID.
     */
    public function settlePayout(string $id, string $status): void
    {
        foreach ($this->payouts as $place => $payout) {
            if ($payout['id'] === $id) {
                $this->payouts[$place]['status'] = $status;
            }
        }
    }

    /**
     * A payout Square paid, of entries each a charge's gross and fee, or a refund's negative gross and fee.
     *
     * @param  list<array{0: string, 1: int, 2: int, 3: ?string}>  $entries  Each entry: its type, gross, fee and payment.
     * @param  int  $payoutFee  A fee Square took from the payout itself.
     * @param  string  $status  The payout's status.
     * @param  string  $location  The location it pays out for.
     * @return string The payout's id.
     */
    public function payout(array $entries, int $payoutFee = 0, string $status = 'PAID', string $location = self::LOCATION): string
    {
        $id = 'po_'.$this->id('');
        $net = 0;
        $listed = [];
        foreach ($entries as [$type, $gross, $fee, $payment]) {
            $net += $gross - $fee;
            $entry = ['id' => $this->id('poe_'), 'payout_id' => $id, 'effective_at' => self::time($this->clock->now()), 'type' => $type, 'gross_amount_money' => self::payoutMoney($gross), 'fee_amount_money' => self::payoutMoney($fee), 'net_amount_money' => self::payoutMoney($gross - $fee)];
            if ($payment !== null) {
                $entry[match ($type) {
                    'REFUND' => 'type_refund_details',
                    'DISPUTE' => 'type_dispute_details',
                    default => 'type_charge_details',
                }] = match ($type) {
                    'REFUND' => ['payment_id' => $payment, 'refund_id' => 'REFUNDOF'.$payment],
                    'DISPUTE' => ['payment_id' => $payment, 'dispute_id' => 'DISPUTEOF'.$payment],
                    default => ['payment_id' => $payment],
                };
            }
            $listed[] = $entry;
        }
        $this->payouts[] = ['id' => $id, 'status' => $status, 'location_id' => $location, 'created_at' => self::time($this->clock->now()), 'updated_at' => self::time($this->clock->now()), 'amount_money' => self::payoutMoney($net - $payoutFee), 'destination' => ['type' => 'BANK_ACCOUNT'], 'version' => 2, 'type' => 'BATCH', 'arrival_date' => $this->clock->now()->format('Y-m-d'), 'end_to_end_id' => $this->id('E2E')];
        $this->entries[$id] = $listed;

        return $id;
    }

    /**
     * The answer to one request, as the reference gives it, naming the version it was made under.
     *
     * @param  Request  $request  The request.
     */
    private function respond(Request $request): PromiseInterface
    {
        $asked = $request->header('Square-Version')[0] ?? null;
        $version = is_string($asked) ? $asked : null;
        $endpoint = $request->method().' '.self::pathOf($request);
        $loses = in_array($endpoint, $this->losesNext, true) || ($this->losing[$endpoint] ?? 0) > 0;
        $this->losing[$endpoint] = in_array($endpoint, $this->losesNext, true) ? SquareSdk::RETRIES : max(0, ($this->losing[$endpoint] ?? 0) - 1);
        $bare = in_array($endpoint, $this->answersBare, true);
        $this->losesNext = array_values(array_diff($this->losesNext, [$endpoint]));
        $this->answersBare = array_values(array_diff($this->answersBare, [$endpoint]));
        $answer = $this->respondTo($request);
        if ($loses) {
            return Factory::failedConnection()($request);
        }
        if ($bare) {
            return self::json([]);
        }

        return $version === null ? $answer : $answer->then(static fn (ResponseInterface $response): ResponseInterface => $response->withHeader('Square-Version', $version));
    }

    /**
     * What Square makes of one request, as the reference gives it.
     *
     * @param  Request  $request  The request.
     */
    private function respondTo(Request $request): PromiseInterface
    {
        if ($this->overLimit) {
            return self::json(['errors' => [['category' => 'RATE_LIMIT_ERROR', 'code' => 'RATE_LIMITED']]], 429);
        }
        if ($this->failing || in_array($request->method().' '.self::pathOf($request), $this->failingOn, true)) {
            return self::json(['errors' => [['category' => 'API_ERROR', 'code' => 'INTERNAL_SERVER_ERROR']]], 500);
        }
        if (! $request->hasHeader('Authorization', 'Bearer '.RecordedSquare::TOKEN)) {
            return self::json(['errors' => [['category' => 'AUTHENTICATION_ERROR', 'code' => 'UNAUTHORIZED', 'detail' => 'This request could not be authorized.']]], 401);
        }
        $path = self::pathOf($request);
        $segments = explode('/', $path);
        $method = $request->method();
        $query = self::queryOf($request);
        $body = $method === 'POST' ? $request->data() : [];

        return match (true) {
            $method === 'POST' && $path === 'payments' => $this->keyed($body, fn (): mixed => $this->createPayment($body)),
            $method === 'GET' && $path === 'payments' => $this->listPayments($query),
            $method === 'GET' && $segments[0] === 'payments' && count($segments) === 2 => isset($this->payments[$segments[1]]) ? self::json(['payment' => $this->payments[$segments[1]]]) : self::notFound(),
            $method === 'POST' && $path === 'customers' => $this->keyed($body, fn (): mixed => $this->createCustomer($body)),
            $method === 'POST' && $path === 'customers/bulk-retrieve' => $this->bulkCustomers($body),
            $method === 'POST' && $path === 'customers/search' => $this->searchCustomers($body),
            $method === 'GET' && $path === 'cards' => $this->listCards($query),
            $method === 'DELETE' && $segments[0] === 'customers' && count($segments) === 2 => $this->deleteCustomer(rawurldecode($segments[1])),
            $method === 'GET' && $segments[0] === 'customers' && count($segments) === 2 => isset($this->customers[rawurldecode($segments[1])]) ? self::json(['customer' => ['id' => rawurldecode($segments[1]), 'creation_source' => 'THIRD_PARTY', 'version' => 0]]) : self::json(['errors' => [['code' => 'NOT_FOUND', 'detail' => 'Customer with ID `'.rawurldecode($segments[1]).'` not found.', 'category' => 'INVALID_REQUEST_ERROR']]], 404),
            $method === 'POST' && $path === 'cards' => $this->keyed($body, fn (): mixed => $this->createCard($body)),
            $method === 'POST' && $segments[0] === 'cards' && count($segments) === 3 && $segments[2] === 'disable' => $this->disable(rawurldecode($segments[1])),
            $method === 'POST' && $path === 'refunds' => $this->keyed($body, fn (): mixed => $this->refund($body), ['code' => 'CONFLICTING_PARAMETERS', 'detail' => 'existing refund with same idempotency key has other parameters', 'field' => 'amount_money.amount', 'category' => 'INVALID_REQUEST_ERROR']),
            $method === 'GET' && $segments[0] === 'refunds' && count($segments) === 2 => isset($this->refunds[$segments[1]]) ? self::json(['refund' => $this->refunds[$segments[1]]]) : self::notFound(),
            $method === 'GET' && $path === 'locations' => self::json(['locations' => [self::location(self::LOCATION, 'Online'), self::location(self::REGISTER_LOCATION, 'Front desk')]]),
            $method === 'GET' && $segments[0] === 'locations' && count($segments) === 2 => in_array($segments[1], [self::LOCATION, self::REGISTER_LOCATION], true) ? self::json(['location' => self::location($segments[1], $segments[1] === self::REGISTER_LOCATION ? 'Front desk' : 'Online')]) : self::notFound(),
            $method === 'POST' && $path === 'catalog/batch-retrieve' => $this->batchCatalogue($body),
            $method === 'POST' && $path === 'orders/batch-retrieve' => self::json(['orders' => array_values(array_filter($this->orders, static fn (array $order): bool => in_array($order['id'], is_array($body['order_ids'] ?? null) ? $body['order_ids'] : [], true)))]),
            $method === 'GET' && $path === 'payouts' => $this->paged(array_values(array_filter($this->payouts, fn (array $payout): bool => $payout['location_id'] === ($query['location_id'] ?? self::LOCATION) && $this->within($payout, $query))), 'payouts', $query),
            $method === 'GET' && $segments[0] === 'payouts' && ($segments[2] ?? null) === 'payout-entries' => isset($this->entries[$segments[1]]) ? $this->paged($this->entries[$segments[1]], 'payout_entries', $query) : self::notFound(),
            default => self::json(['errors' => [['category' => 'INVALID_REQUEST_ERROR', 'code' => 'NOT_FOUND', 'detail' => 'No such endpoint.']]], 404),
        };
    }

    /**
     * A call made under an idempotency key: the first answer is kept, and a repeat with the same body
     * answers it again.
     *
     * @param  array<array-key, mixed>  $body  The body.
     * @param  \Closure(): array{0: array<string, mixed>, 1: int}  $make  Makes the first answer: its body and its status.
     * @param  ?array<string, string>  $reused  The error a repeat asked another way is answered with: a
     *                                          refund's is CONFLICTING_PARAMETERS, as the sandbox answers
     *                                          one of another amount; null for IDEMPOTENCY_KEY_REUSED.
     */
    private function keyed(array $body, \Closure $make, ?array $reused = null): PromiseInterface
    {
        $key = $body['idempotency_key'] ?? null;
        if (! is_string($key) || strlen($key) < 1 || strlen($key) > 45) {
            return self::json(['errors' => [['category' => 'INVALID_REQUEST_ERROR', 'code' => 'INVALID_VALUE', 'field' => 'idempotency_key']]], 400);
        }
        $asked = (string) json_encode($body);
        if (isset($this->keys[$key])) {
            return $this->keys[$key][0] === $asked ? self::json(...$this->keys[$key][1]) : self::json(['errors' => [$reused ?? ['code' => 'IDEMPOTENCY_KEY_REUSED', 'detail' => 'Different request parameters used for the same idempotency_key: '.$key.'.', 'category' => 'INVALID_REQUEST_ERROR']]], 400);
        }
        $answer = $make();
        $this->keys[$key] = [$asked, $answer];

        return self::json(...$answer);
    }

    /**
     * CreatePayment.
     *
     * @param  array<array-key, mixed>  $body  The body.
     * @return array{0: array<string, mixed>, 1: int} Its body and its status.
     */
    private function createPayment(array $body): array
    {
        $source = is_string($body['source_id'] ?? null) ? $body['source_id'] : '';
        $amount = is_array($body['amount_money'] ?? null) && is_int($body['amount_money']['amount'] ?? null) ? $body['amount_money']['amount'] : 0;
        $customer = is_string($body['customer_id'] ?? null) ? $body['customer_id'] : null;
        $reference = is_string($body['reference_id'] ?? null) ? $body['reference_id'] : null;
        $location = is_string($body['location_id'] ?? null) ? $body['location_id'] : self::LOCATION;
        if (! in_array($location, [self::LOCATION, self::REGISTER_LOCATION], true)) {
            return self::kept(['errors' => [['code' => 'BAD_REQUEST', 'detail' => 'Not authorized to take payments with location_id='.$location, 'field' => 'location_id', 'category' => 'INVALID_REQUEST_ERROR']]], 400);
        }
        if ($reference !== null && strlen($reference) > 40) {
            return self::kept(['errors' => [['category' => 'INVALID_REQUEST_ERROR', 'code' => 'VALUE_TOO_LONG', 'field' => 'reference_id']]], 400);
        }
        $refundsEnd = null;
        if (str_starts_with($source, 'cnon:')) {
            $word = $this->spend($source);
            if ($word === null) {
                return self::kept(['errors' => [['code' => 'CARD_TOKEN_USED', 'detail' => 'Card nonce already used.', 'category' => 'INVALID_REQUEST_ERROR']]], 400);
            }
            if (str_starts_with($word, 'refunds_')) {
                $refundsEnd = substr($word, 8);
                $word = 'ok';
            }
            $word = str_starts_with($word, 'later_') ? 'ok' : $word;
        } else {
            $card = $this->cards[$source] ?? null;
            if ($customer === null) {
                return self::kept(['errors' => [['code' => 'BAD_REQUEST', 'detail' => 'customer_id must be present when supplying customer payment on file in the source_id', 'category' => 'INVALID_REQUEST_ERROR']]], 400);
            }
            if ($card === null || $card['enabled'] !== true || $card['customer_id'] !== $customer) {
                return self::kept(['errors' => [['code' => 'NOT_FOUND', 'detail' => 'Did not find matching card', 'field' => 'source_id', 'category' => 'INVALID_REQUEST_ERROR']]], 404);
            }
            if (! isset($this->customers[$customer])) {
                return self::kept(['errors' => [['code' => 'NOT_FOUND', 'detail' => 'Customer not found', 'category' => 'INVALID_REQUEST_ERROR']]], 404);
            }
            $word = $this->later[$source] ?? 'ok';
        }
        $status = match ($word) {
            'ok' => 'COMPLETED',
            'pending' => 'PENDING',
            default => 'FAILED',
        };
        $order = $this->id('ORD');
        $code = self::DECLINES[$word] ?? null;
        $payment = $this->payment($location, $amount, $status, $reference, $customer, $code, $order, self::APPLICATION_ID, 'ECOMMERCE_API');
        $this->orders[$order] = ['id' => $order, 'location_id' => $location, 'state' => 'COMPLETED', 'total_tax_money' => self::money(0), 'total_money' => self::money($amount), 'tenders' => $status === 'FAILED' ? [] : [['id' => $payment['id'], 'location_id' => $location, 'transaction_id' => $order, 'amount_money' => self::money($amount), 'type' => 'CARD', 'payment_id' => $payment['id']]], 'net_amounts' => ['total_money' => self::money($amount), 'tax_money' => self::money(0)]];
        if ($status === 'FAILED') {
            $errors = ['errors' => [['code' => $code, 'detail' => 'Authorization error: \''.$code.'\'', 'category' => 'PAYMENT_METHOD_ERROR']]];

            return self::kept($this->declinesBare ? $errors : [...$errors, 'payment' => $payment], 400);
        }
        if ($reference !== null) {
            $this->taken[$reference] = $this->timesTaken($reference) + 1;
        }
        if ($refundsEnd !== null) {
            $this->refundsEnd[(string) $payment['id']] = $refundsEnd;
        }

        return self::kept(['payment' => $payment]);
    }

    /**
     * CreateCustomer, which needs one of a name, a company, an address or a telephone number.
     *
     * @param  array<array-key, mixed>  $body  The body.
     * @return array{0: array<string, mixed>, 1: int} Its body and its status.
     */
    private function createCustomer(array $body): array
    {
        if (array_intersect(['given_name', 'family_name', 'company_name', 'email_address', 'phone_number'], array_keys($body)) === []) {
            return self::kept(['errors' => [['category' => 'INVALID_REQUEST_ERROR', 'code' => 'BAD_REQUEST', 'detail' => 'At least one of the following must be provided.']]], 400);
        }
        $id = $this->id('CUST');
        $this->customers[$id] = '';
        if (is_string($body['reference_id'] ?? null)) {
            $this->customerReferences[$id] = $body['reference_id'];
        }

        return self::kept(['customer' => ['id' => $id, 'created_at' => self::time($this->clock->now()), 'updated_at' => self::time($this->clock->now()), 'given_name' => $body['given_name'] ?? null, 'reference_id' => $body['reference_id'] ?? null, 'preferences' => ['email_unsubscribed' => false], 'creation_source' => 'THIRD_PARTY', 'version' => 0]]);
    }

    /**
     * CreateCard, from a single-use token or from a payment of the card.
     *
     * @param  array<array-key, mixed>  $body  The body.
     * @return array{0: array<string, mixed>, 1: int} Its body and its status.
     */
    private function createCard(array $body): array
    {
        $source = is_string($body['source_id'] ?? null) ? $body['source_id'] : '';
        $customer = is_array($body['card'] ?? null) && is_string($body['card']['customer_id'] ?? null) ? $body['card']['customer_id'] : '';
        if (! isset($this->customers[$customer])) {
            return self::kept(['errors' => [['category' => 'INVALID_REQUEST_ERROR', 'code' => 'CUSTOMER_NOT_FOUND', 'detail' => 'Customer with ID `'.$customer.'` not found.', 'field' => 'card.customer_id']]], 400);
        }
        if (str_starts_with($source, 'cnon:')) {
            $word = $this->spend($source);
            if ($word === null) {
                return self::kept(['errors' => [['category' => 'INVALID_REQUEST_ERROR', 'code' => 'CARD_TOKEN_USED', 'field' => 'source_id']]], 400);
            }
            if (isset(self::DECLINES[$word])) {
                return self::kept(['errors' => [['category' => 'INVALID_REQUEST_ERROR', 'code' => 'INVALID_CARD_DATA', 'detail' => 'Invalid card data.', 'field' => 'source_id']]], 400);
            }
            $later = str_starts_with($word, 'later_') ? substr($word, 6) : $word;
        } else {
            $payment = $this->payments[$source] ?? null;
            if ($payment === null || $payment['status'] !== 'COMPLETED') {
                return self::kept(['errors' => [['category' => 'INVALID_REQUEST_ERROR', 'code' => 'NOT_FOUND', 'field' => 'source_id']]], 404);
            }
            if (isset($this->used[$source])) {
                return self::kept(['errors' => [['category' => 'INVALID_REQUEST_ERROR', 'code' => 'SOURCE_USED', 'detail' => 'Source was used before.', 'field' => 'source_id']]], 400);
            }
            $this->used[$source] = true;
            $later = 'ok';
        }
        $id = 'ccof:'.$this->id('');
        $mark = is_array($body['card'] ?? null) && is_string($body['card']['reference_id'] ?? null) ? $body['card']['reference_id'] : null;
        $this->cards[$id] = array_filter(['id' => $id, 'card_brand' => 'VISA', 'last_4' => '1111', 'exp_month' => 11, 'exp_year' => (int) $this->clock->now()->format('Y') + 3, 'billing_address' => ['postal_code' => '00000'], 'fingerprint' => 'sq-1-RecordedFingerprintOfTheSampleCard', 'customer_id' => $customer, 'merchant_id' => 'MRECORDED01', 'reference_id' => $mark, 'enabled' => true, 'card_type' => 'CREDIT', 'prepaid_type' => 'NOT_PREPAID', 'bin' => '411111', 'created_at' => $this->clock->now()->format('Y-m-d\\TH:i:s\\Z'), 'version' => 1, 'hsa_fsa' => false], static fn (mixed $value): bool => $value !== null);
        $this->later[$id] = $later === 'succeeded' ? 'ok' : $later;

        return self::kept(['card' => $this->cards[$id]]);
    }

    /**
     * DisableCard, which answers the card disabled however often it is asked.
     *
     * @param  string  $id  The card's id.
     */
    private function disable(string $id): PromiseInterface
    {
        if (! isset($this->cards[$id])) {
            return self::json(['errors' => [['category' => 'INVALID_REQUEST_ERROR', 'code' => 'NOT_FOUND', 'detail' => 'Card with ID '.$id.' not found', 'field' => 'card_id']]], 404);
        }
        if ($this->cards[$id]['enabled'] === true) {
            $this->cards[$id] = [...$this->cards[$id], 'enabled' => false, 'disabled_at' => $this->clock->now()->format('Y-m-d\\TH:i:s\\Z'), 'version' => 2];
        }

        return self::json(['card' => $this->cards[$id]]);
    }

    /**
     * RefundPayment, of no more than is left of what the payment took, ending as the payment's token chose.
     *
     * @param  array<array-key, mixed>  $body  The body.
     * @return array{0: array<string, mixed>, 1: int} Its body and its status.
     */
    private function refund(array $body): array
    {
        $paymentId = is_string($body['payment_id'] ?? null) ? $body['payment_id'] : '';
        $payment = $this->payments[$paymentId] ?? null;
        if ($payment === null) {
            return self::kept(['errors' => [['code' => 'NOT_FOUND', 'detail' => 'Could not find payment with id: '.$paymentId, 'category' => 'INVALID_REQUEST_ERROR']]], 404);
        }
        $amount = is_array($body['amount_money'] ?? null) && is_int($body['amount_money']['amount'] ?? null) ? $body['amount_money']['amount'] : 0;
        $taken = is_array($payment['amount_money']) && is_int($payment['amount_money']['amount']) ? $payment['amount_money']['amount'] : 0;
        if ($payment['status'] !== 'COMPLETED' || $amount < 1 || $amount > $taken - ($this->refunded[$paymentId] ?? 0)) {
            return self::kept(['errors' => [['code' => 'REFUND_AMOUNT_INVALID', 'detail' => 'The requested refund amount exceeds the amount available to refund.', 'field' => 'amount_money.amount', 'category' => 'REFUND_ERROR']]], 400);
        }
        if (($this->refundsEnd[$paymentId] ?? null) === 'notRefundable') {
            return self::kept(['errors' => [['category' => 'INVALID_REQUEST_ERROR', 'code' => 'PAYMENT_NOT_REFUNDABLE', 'detail' => 'The payment is too old to be refunded.']]], 400);
        }
        $status = match ($this->refundsEnd[$paymentId] ?? 'ok') {
            'ok', 'succeeded' => 'COMPLETED',
            'pending' => 'PENDING',
            default => 'FAILED',
        };
        $id = $this->refundRecord($paymentId, $amount, 0, $status, is_string($body['reason'] ?? null) ? $body['reason'] : null);
        if ($status !== 'FAILED') {
            $this->refunded[$paymentId] = ($this->refunded[$paymentId] ?? 0) + $amount;
            $this->payments[$paymentId]['refunded_money'] = self::money($this->refunded[$paymentId]);
            $this->payments[$paymentId]['updated_at'] = self::time($this->clock->now());
            $reason = is_string($body['reason'] ?? null) ? $body['reason'] : '';
            $reference = preg_match('/^Refund (\S+)$/', $reason, $match) === 1 ? $match[1] : $reason;
            $this->givenBack[$reference] = $this->timesGivenBack($reference) + 1;
        }

        return self::kept(['refund' => $this->refunds[$id]]);
    }

    /**
     * ListPayments: by location, made between two moments, or changed between two, in either order, a
     * page at a time.
     *
     * @param  array<string, string>  $query  The query.
     */
    private function listPayments(array $query): PromiseInterface
    {
        $location = $query['location_id'] ?? self::LOCATION;
        $byChange = isset($query['updated_at_begin_time']) || isset($query['updated_at_end_time']);
        $payments = array_values(array_filter($this->payments, fn (array $payment): bool => $payment['location_id'] === $location && ($byChange ? $this->changedWithin($payment, $query) : $this->within($payment, $query))));
        if ($byChange) {
            usort($payments, static fn (array $one, array $other): int => strcmp((string) $one['updated_at'], (string) $other['updated_at']));
        }
        if (($query['sort_order'] ?? 'DESC') === 'DESC') {
            $payments = array_reverse($payments);
        }

        return $this->paged($payments, 'payments', $query);
    }

    /**
     * Whether an object was made within the query's moments.
     *
     * @param  array<string, mixed>  $object  The object.
     * @param  array<string, string>  $query  The query.
     */
    private function within(array $object, array $query): bool
    {
        $at = SquareTerms::time($object['created_at'] ?? null);
        $from = SquareTerms::time($query['begin_time'] ?? null);
        $until = SquareTerms::time($query['end_time'] ?? null) ?? $this->clock->now();

        return $at !== null && ($from === null || $at >= $from) && $at <= $until;
    }

    /**
     * Whether an object was changed within the query's moments of change.
     *
     * @param  array<string, mixed>  $object  The object.
     * @param  array<string, string>  $query  The query.
     */
    private function changedWithin(array $object, array $query): bool
    {
        $at = SquareTerms::time($object['updated_at'] ?? null);
        $from = SquareTerms::time($query['updated_at_begin_time'] ?? null);
        $until = SquareTerms::time($query['updated_at_end_time'] ?? null) ?? $this->clock->now();

        return $at !== null && ($from === null || $at >= $from) && $at <= $until;
    }

    /**
     * BulkRetrieveCustomers: each customer asked for, by its id, or an error where there is none.
     *
     * @param  array<array-key, mixed>  $body  The body.
     */
    private function bulkCustomers(array $body): PromiseInterface
    {
        $responses = [];
        foreach (is_array($body['customer_ids'] ?? null) ? $body['customer_ids'] : [] as $id) {
            if (! is_string($id)) {
                continue;
            }
            $responses[$id] = isset($this->customers[$id])
                ? ['customer' => array_filter(['id' => $id, 'email_address' => $this->customers[$id] === '' ? null : $this->customers[$id]], static fn (mixed $value): bool => $value !== null)]
                : ['errors' => [['code' => 'NOT_FOUND', 'detail' => 'Customer with ID `'.$id.'` not found.', 'category' => 'INVALID_REQUEST_ERROR']]];
        }

        return self::json(['responses' => $responses]);
    }

    /**
     * SearchCustomers by `query.filter.reference_id.exact`, which Square compares without regard to case:
     * the customers that carry the reference, a page at a time.
     *
     * @param  array<array-key, mixed>  $body  The body.
     */
    private function searchCustomers(array $body): PromiseInterface
    {
        $query = is_array($body['query'] ?? null) ? $body['query'] : [];
        $filter = is_array($query['filter'] ?? null) ? $query['filter'] : [];
        $reference = is_array($filter['reference_id'] ?? null) ? ($filter['reference_id']['exact'] ?? null) : null;
        if (! is_string($reference)) {
            return self::json(['errors' => [['category' => 'INVALID_REQUEST_ERROR', 'code' => 'BAD_REQUEST', 'field' => 'query.filter']]], 400);
        }
        $found = [];
        foreach ($this->customerReferences as $id => $kept) {
            if (isset($this->customers[$id]) && strcasecmp($kept, $reference) === 0) {
                $found[] = ['id' => $id, 'reference_id' => $kept, 'creation_source' => 'THIRD_PARTY'];
            }
        }
        $cursor = is_string($body['cursor'] ?? null) ? ['cursor' => $body['cursor']] : [];

        return $this->paged($found, 'customers', [...$cursor, 'limit' => (string) (is_int($body['limit'] ?? null) ? $body['limit'] : 100)]);
    }

    /**
     * ListCards: the enabled cards on file of a customer, of a reference, or both, a page of 25 at a time.
     *
     * @param  array<string, string>  $query  The query.
     */
    private function listCards(array $query): PromiseInterface
    {
        $cards = array_values(array_filter($this->cards, static fn (array $card): bool => ($card['enabled'] === true || ($query['include_disabled'] ?? 'false') === 'true')
            && (! isset($query['customer_id']) || $card['customer_id'] === $query['customer_id'])
            && (! isset($query['reference_id']) || ($card['reference_id'] ?? null) === $query['reference_id'])));

        return $this->paged($cards, 'cards', [...$query, 'limit' => '25']);
    }

    /**
     * DeleteCustomer, which takes the customer out of the directory and leaves its cards on file as they
     * were, enabled and listed, though no payment can be made of them any more.
     *
     * @param  string  $id  The customer's id.
     */
    private function deleteCustomer(string $id): PromiseInterface
    {
        if (! isset($this->customers[$id])) {
            return self::json(['errors' => [['code' => 'NOT_FOUND', 'detail' => 'Customer with ID `'.$id.'` not found.', 'category' => 'INVALID_REQUEST_ERROR']]], 404);
        }
        unset($this->customers[$id]);

        return self::json([]);
    }

    /**
     * A page of a list, with the cursor of the next where there is one.
     *
     * @param  list<array<string, mixed>>  $items  The items.
     * @param  string  $field  The list's field.
     * @param  array<string, string>  $query  The query.
     */
    private function paged(array $items, string $field, array $query): PromiseInterface
    {
        $limit = min(100, max(1, (int) ($query['limit'] ?? 100)));
        $cursor = $query['cursor'] ?? null;
        if ($cursor !== null && preg_match('/^page-(\d+)$/', $cursor, $match) !== 1) {
            return self::json(['errors' => [['code' => 'BAD_REQUEST', 'detail' => 'Invalid cursor: '.$cursor, 'field' => 'cursor', 'category' => 'INVALID_REQUEST_ERROR']]], 400);
        }
        $start = $cursor === null ? 0 : (int) $match[1];
        $page = array_slice($items, $start, $limit);

        return self::json(array_filter([$field => $page, 'cursor' => $start + $limit < count($items) ? 'page-'.($start + $limit) : null], static fn (mixed $value): bool => $value !== null));
    }

    /**
     * Use a single-use token once.
     *
     * @param  string  $token  The token.
     * @return ?string The word it chooses; null for one used already.
     */
    private function spend(string $token): ?string
    {
        if (isset($this->used[$token])) {
            return null;
        }
        $this->used[$token] = true;

        return preg_match('/^cnon:([A-Za-z_]+)-/', $token, $match) === 1 ? $match[1] : 'ok';
    }

    /**
     * Make and keep a payment.
     *
     * @param  string  $location  Its location.
     * @param  int  $amount  Its amount, in cents.
     * @param  string  $status  Its status.
     * @param  ?string  $reference  Its reference_id.
     * @param  ?string  $customer  Its customer.
     * @param  ?string  $code  Why it failed.
     * @param  string  $order  Its order.
     * @param  string  $application  The application that made it.
     * @param  string  $product  The product of Square's it was made through.
     * @return array<string, mixed>
     */
    private function payment(string $location, int $amount, string $status, ?string $reference, ?string $customer, ?string $code, string $order, string $application, string $product): array
    {
        $at = $this->clock->now();
        $now = self::time($at);
        $id = $this->id('PAY');
        $failed = $status === 'FAILED';
        $onFile = $product === 'ECOMMERCE_API' && $customer !== null;
        $error = $code === null ? null : [['code' => $code, 'detail' => 'Authorization error: \''.$code.'\'', 'category' => 'PAYMENT_METHOD_ERROR']];
        $payment = array_filter([
            'id' => $id,
            'created_at' => $now,
            'updated_at' => $now,
            'amount_money' => self::money($amount),
            'status' => $status,
            'delay_duration' => 'PT168H',
            'source_type' => 'CARD',
            'card_details' => array_filter([
                'status' => $failed ? 'FAILED' : ($status === 'COMPLETED' ? 'CAPTURED' : 'AUTHORIZED'),
                'card' => ['card_brand' => 'VISA', 'last_4' => '1111', 'exp_month' => 11, 'exp_year' => (int) $at->format('Y') + 3, 'fingerprint' => 'sq-1-RecordedFingerprintOfTheSampleCard', 'card_type' => 'CREDIT', 'prepaid_type' => 'NOT_PREPAID', 'bin' => '411111'],
                'entry_method' => $onFile ? 'ON_FILE' : 'KEYED',
                'cvv_status' => $onFile ? 'CVV_NOT_CHECKED' : 'CVV_ACCEPTED',
                'avs_status' => 'AVS_ACCEPTED',
                'statement_description' => $failed ? null : 'SQ *SAMPLE SELLER',
                'errors' => $error,
                'card_payment_timeline' => array_filter(['authorized_at' => $now, 'captured_at' => $status === 'COMPLETED' ? $now : null], static fn (mixed $value): bool => $value !== null),
            ], static fn (mixed $value): bool => $value !== null),
            'location_id' => $location,
            'order_id' => $order,
            'reference_id' => $reference,
            'risk_evaluation' => $failed ? null : ['created_at' => $now, 'risk_level' => 'NORMAL'],
            'customer_id' => $customer,
            'total_money' => self::money($amount),
            'approved_money' => self::money($failed ? 0 : $amount),
            'receipt_number' => $failed ? null : substr($id, 0, 4),
            'receipt_url' => $failed ? null : 'https://receipts.example.org/preview/'.$id,
            'delay_action' => 'CANCEL',
            'delayed_until' => self::time($at->modify('+7 days')),
            'application_details' => ['square_product' => $product, 'application_id' => $application],
            'version_token' => 'v'.$this->made,
        ], static fn (mixed $value): bool => $value !== null);
        $this->payments[$id] = $payment;

        return $payment;
    }

    /**
     * A new id of Square's form: letters and digits.
     *
     * @param  string  $prefix  What it begins with, for a reader of the test.
     */
    private function id(string $prefix): string
    {
        $this->made++;

        return $prefix.strtoupper(substr(hash('sha256', 'recorded-'.$this->made), 0, 20));
    }

    /**
     * The path of a request under /v2/.
     *
     * @param  Request  $request  The request.
     */
    private static function pathOf(Request $request): string
    {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        return trim((string) preg_replace('#^/v2/#', '', $path), '/');
    }

    /**
     * The query of a request.
     *
     * @param  Request  $request  The request.
     * @return array<string, string>
     */
    private static function queryOf(Request $request): array
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $strings = [];
        foreach ($query as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $strings[$key] = $value;
            }
        }

        return $strings;
    }

    /**
     * A location of the seller's.
     *
     * @param  string  $id  Its id.
     * @param  string  $name  Its name.
     * @return array<string, mixed>
     */
    private static function location(string $id, string $name): array
    {
        return ['id' => $id, 'name' => $name, 'status' => 'ACTIVE', 'country' => 'US', 'currency' => 'USD', 'capabilities' => ['CREDIT_CARD_PROCESSING', 'AUTOMATIC_TRANSFERS'], 'merchant_id' => 'MRECORDED01', 'type' => 'PHYSICAL'];
    }

    /**
     * An amount as the Payments API writes it.
     *
     * @param  int  $amount  In cents.
     * @return array{amount: int, currency: string}
     */
    private static function money(int $amount): array
    {
        return ['amount' => $amount, 'currency' => 'USD'];
    }

    /**
     * An amount as the Payouts API writes it.
     *
     * @param  int  $amount  In cents.
     * @return array{amount: int, currency_code: string}
     */
    private static function payoutMoney(int $amount): array
    {
        return ['amount' => $amount, 'currency_code' => 'USD'];
    }

    /**
     * A moment as Square writes it.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     */
    private static function time(\DateTimeImmutable $at): string
    {
        return SquareTerms::timeText($at);
    }

    /**
     * An answer kept under its key: its body and its status.
     *
     * @param  array<string, mixed>  $body  The body.
     * @param  int  $status  The status.
     * @return array{0: array<string, mixed>, 1: int}
     */
    private static function kept(array $body, int $status = 200): array
    {
        return [$body, $status];
    }

    /**
     * Not found, as Square answers it.
     */
    private static function notFound(): PromiseInterface
    {
        return self::json(['errors' => [['category' => 'INVALID_REQUEST_ERROR', 'code' => 'NOT_FOUND', 'detail' => 'Not found.']]], 404);
    }

    /**
     * An answer of Square's, of JSON.
     *
     * @param  array<string, mixed>  $body  The body.
     * @param  int  $status  The status.
     */
    private static function json(array $body, int $status = 200): PromiseInterface
    {
        return Factory::response((string) json_encode($body === [] ? new \stdClass : $body), $status, ['Content-Type' => 'application/json']);
    }
}
