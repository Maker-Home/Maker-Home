<?php

declare(strict_types=1);

namespace Plugins\PayPal;

use App\Contracts\Capabilities\PaymentPeriodRequest;
use App\Contracts\Capabilities\PaymentSubscriptionPayment;
use App\Contracts\Capabilities\PaymentSubscriptionPaymentPage;
use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\PluginNonsense;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Integrations\PaymentFields;
use App\Support\Memberships\Money;
use App\Support\Refusal;

/**
 * The payments PayPal took over a period for the subscriptions it runs itself, read for the core
 * (docs/design.md MIG-35) from PayPal's transaction search ({@see PayPalApi::searchTransactions()}), with
 * each record's payer asked for beside its details. It only reads.
 *
 * PayPal's search names, in `paypal_reference_id`, "the PayPal-generated base ID" of a record, and in
 * `paypal_reference_id_type` what that id is: `SUB` for a subscription. A record is kept when its id is of
 * that type, its event code is a payment received (T00xx), its amount is above nothing and its status is
 * the one the search gives a completed transaction, `S`; every other record (an order's or a transaction's
 * reference, a refund, a payment pending or denied) is left out. Each payment kept is named by the
 * subscription's id as its key and its own `transaction_id`, with its amount, its time, and the payer's
 * `email_address` where it is an email address. To confirm against PayPal's production account: that a
 * legacy subscription's payment carries its `I-` id there with the type `SUB`, which event code it
 * carries (any T00xx is taken, so the code need not be T0002), and that the payer is answered to a REST
 * app with Transaction search alone.
 *
 * The period is read in windows of at most {@see PayPalReading::WINDOW_DAYS} days, the oldest first. A page
 * is one page of PayPal's search, of as many records as the page asks; its cursor is `<window>:<page>`, the
 * window counted from 0 and the page from 1, and a cursor of any other shape, or of a window outside the
 * period, is refused. The pages of one reading share the access token the API keeps, asked for again
 * only as it nears its end ({@see PayPalApi::accessToken()}), and a 401 asks one more once.
 *
 * A search PayPal does not allow (403, or 401 again with a new token) is refused `settingsNeeded`, with words
 * that say to give the REST app Transaction search; PayPal failing on its side is refused `unavailable`. No
 * id, amount or address is logged, and none is in a refusal or an exception.
 */
final readonly class PayPalSubscriptionPayments
{
    /** The groups of fields the search is asked for: each record's details and its payer. */
    public const string FIELDS = 'transaction_info,payer_info';

    /** The type PayPal's search gives a reference that names a subscription. */
    private const string SUBSCRIPTION = 'SUB';

    /** The event codes of a payment received. */
    private const string PAYMENT_RECEIVED = '/^T00\d{2}\z/';

    /** The status PayPal's search gives a transaction that completed. */
    private const string COMPLETED = 'S';

    /** The shape of a cursor this read gives: the window, from 0, and the page, from 1. */
    private const string CURSOR = '/^(0|[1-9]\d{0,5}):([1-9]\d{0,5})\z/';

    /**
     * @param  PayPalApi  $api  PayPal's REST API.
     */
    public function __construct(private PayPalApi $api) {}

    /**
     * One page of the subscription payments taken over a period.
     *
     * @param  PaymentPeriodRequest  $request  The period and the page.
     * @param  PayPalSettings  $settings  The settings.
     * @return PaymentSubscriptionPaymentPage|Refusal A refusal with code `invalidArgument` for a cursor it did not
     *                                                give; `settingsNeeded` for a search PayPal does not
     *                                                allow; `unavailable` for settings that are not
     *                                                complete, or PayPal failing the search on its side.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When its answer is past the size limit.
     * @throws PluginNonsense When an answer is not of the shape PayPal documents.
     */
    public function read(PaymentPeriodRequest $request, PayPalSettings $settings): PaymentSubscriptionPaymentPage|Refusal
    {
        $windows = self::windows($request->from, $request->until);
        $window = 0;
        $page = 1;
        if ($request->page->cursor !== null) {
            if (preg_match(self::CURSOR, $request->page->cursor, $found) !== 1 || (int) $found[1] >= count($windows)) {
                return new Refusal(RefusalCode::InvalidArgument, 'That page is not one this plugin gave.', 'The cursor is not a window and a page of the period.');
            }
            $window = (int) $found[1];
            $page = (int) $found[2];
        }
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return $refused;
        }
        $search = PayPalSearchRead::begin($this->api, $settings);
        if ($search instanceof Refusal) {
            return $search;
        }
        [$from, $until] = $windows[$window];
        $response = $search->search($from, $until, $page, self::FIELDS, $request->page->limit);
        if ($response instanceof Refusal) {
            return $response;
        }
        if (! $response->understood && $response->status >= 200 && $response->status < 300) {
            throw new PluginNonsense('PayPal\'s transaction search did not answer in JSON.');
        }
        if (! $response->succeeded()) {
            return self::refused($response);
        }
        $details = $response->body['transaction_details'] ?? null;
        $total = $response->body['total_pages'] ?? null;
        if (! is_array($details) || ! array_is_list($details) || ! is_int($total) || $total < 0) {
            throw new PluginNonsense('PayPal\'s transaction search does not answer its transactions and its count of pages.');
        }
        $payments = [];
        foreach ($details as $detail) {
            $payment = self::payment($detail);
            if ($payment !== null) {
                $payments[] = $payment;
            }
        }
        $next = match (true) {
            $page < $total => $window.':'.($page + 1),
            $window + 1 < count($windows) => ($window + 1).':1',
            default => null,
        };

        return new PaymentSubscriptionPaymentPage($payments, $next);
    }

    /**
     * The windows a period is read in, the oldest first, each at most {@see PayPalReading::WINDOW_DAYS} days.
     *
     * @param  \DateTimeImmutable  $from  The period's first moment.
     * @param  \DateTimeImmutable  $until  The moment after its last.
     * @return non-empty-list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}>
     */
    private static function windows(\DateTimeImmutable $from, \DateTimeImmutable $until): array
    {
        $windows = [];
        for ($start = $from; $start < $until; $start = $end) {
            $end = min($until, $start->modify('+'.PayPalReading::WINDOW_DAYS.' days'));
            $windows[] = [$start, $end];
        }

        return $windows === [] ? [[$from, $until]] : $windows;
    }

    /**
     * A record of the search as a subscription's payment; null for a record that is not one: one whose
     * reference is not a subscription's, whose event code is not a payment received, whose amount is not
     * above nothing, or whose status is not completed.
     *
     * @param  array<array-key, mixed>|scalar|null  $detail  An item of `transaction_details`, as decoded.
     *
     * @throws PluginNonsense When it is not of the shape PayPal documents.
     */
    private static function payment(mixed $detail): ?PaymentSubscriptionPayment
    {
        $record = PayPalReading::record($detail);
        $info = is_array($detail) && is_array($detail['transaction_info'] ?? null) ? $detail['transaction_info'] : [];
        if (($info['paypal_reference_id_type'] ?? null) !== self::SUBSCRIPTION || preg_match(self::PAYMENT_RECEIVED, $record['code']) !== 1
            || $record['amount'] <= 0 || $record['status'] !== self::COMPLETED) {
            return null;
        }
        $key = $info['paypal_reference_id'] ?? null;
        if (! is_string($key) || ! PaymentFields::isProviderReference($key)) {
            throw new PluginNonsense('A subscription\'s payment in PayPal\'s transaction search does not name its subscription.');
        }
        $payer = is_array($detail) && is_array($detail['payer_info'] ?? null) ? $detail['payer_info'] : [];
        $address = $payer['email_address'] ?? null;
        $address = is_string($address) && PaymentFields::isWords($address) && filter_var($address, FILTER_VALIDATE_EMAIL) !== false ? $address : null;

        return new PaymentSubscriptionPayment($key, $record['id'], new Money($record['amount'], $record['currency']), $record['at'], $address);
    }

    /**
     * The refusal of a search PayPal refused. Not allowed (401 with a new token, or 403), as PayPal answers
     * a REST app without the search's scope, is for an admin to set; anything else may pass by itself.
     *
     * @param  PayPalResponse  $response  PayPal's answer, which is not a success.
     */
    private static function refused(PayPalResponse $response): Refusal
    {
        $issue = $response->issue() ?? 'no issue named';
        if ($response->status === 401 || $response->status === 403) {
            return new Refusal(RefusalCode::SettingsNeeded, 'PayPal does not let the plugin search the account\'s transactions. Turn on Transaction search for the account\'s REST app.', "The payment company refused the transaction search (status {$response->status}, {$issue}).");
        }

        return new Refusal(RefusalCode::Unavailable, "PayPal could not search the account's transactions (status {$response->status}, {$issue}). Try again later.", 'The payment company refused the call.');
    }
}
