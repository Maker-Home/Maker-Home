<?php

declare(strict_types=1);

namespace Plugins\PayPal;

use App\Contracts\Capabilities\PaymentPeriodRequest;
use App\Contracts\Capabilities\PaymentSettlement;
use App\Contracts\Capabilities\PaymentSettlementPage;
use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\PluginNonsense;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * What PayPal paid out over a period, read for the core (docs/design.md PAY-14, PAY-51, SEC-45) from
 * PayPal's transaction search ({@see PayPalApi::searchTransactions()}). It only reads.
 *
 * PayPal makes no payouts of its own: money taken stays in the account's balance, and leaves it by a
 * withdrawal to the bank, made by hand or by PayPal's automatic sweep. PayPal's own settlement report
 * reconciles to that withdrawal, and so does this: a payout is a withdrawal, a record whose event code is
 * T0400 to T0403, and what it carried is every record of its currency after the withdrawal of that
 * currency before it, up to it. Where the period holds no withdrawal before it, the records before the
 * period are read back, 31 days at a time, for at most 13 such windows; where none is found so far back,
 * what it carried starts there, and that is logged.
 *
 * Of what it carried, the payments received (T00xx, above nothing, of the status PayPal's search gives a
 * completed transaction, `S`) are its charges and what they came to. What it took back, net and never
 * below nothing, is each payment reversed (T1106), refunded (T1107) or refunded against an authorization
 * (T1120), and each chargeback, its reversal and its reimbursement (T1201, T1202, T1205), as PayPal's page
 * of event codes names them (https://developer.paypal.com/docs/reports/reference/tcodes/). Its fees, net
 * and never below nothing, are each record's fee, the fee records (T01xx), and a fee reversed or refunded
 * (T1108, T1109), with its sign. Whatever else made the withdrawal is its adjustment, so it always adds up:
 * every other reversal (T1101 a withdrawal the bank sent back, T1105 a hold reversed, T1110 and T1111 a
 * dispute's hold and its release, and any other T11xx), every other T12xx (an account's adjustment, a
 * charge-off, an incentive; to confirm: T1207 and T1208, a representment rejected and a buyer's
 * cancellation, which the page does not say more of, are read as adjustments), a payment of any status
 * but completed, holds and releases, and a balance left in the account or drawn on. A balance left by a
 * withdrawal of less than the balance is so an adjustment of it, and of the next. What it paid out is
 * what left the balance: the withdrawal's amount, made positive.
 *
 * A known limit, to confirm: a withdrawal the bank sent back (a T0400 and later its T1101) is read as a
 * payout although the money came back, and its return as an adjustment of the withdrawal after it. Matching
 * the two needs the search's `paypal_reference_id`, which is not read; PayPal's search page shows that
 * field but does not say what it names, so a return's reference to its withdrawal would be settled against
 * the sandbox first.
 *
 * What did not fit is said once for the read, at warning, by event code or status alone: a fee whose sign
 * is not the one expected for its event code (kept in the arithmetic, so it may move into the adjustment),
 * two records of one id that differ (the first kept), and payments of a status other than completed.
 * PayPal's search page gives the statuses D (denied), P (pending), S (completed) and V (reversed); to
 * confirm: which of them a record that changes the balance carries. Records are put in order by their time,
 * then by their id, so two of the same second fall the same way on every read.
 *
 * PayPal shows a transaction up to three hours after it happens, so a period that ended less than three
 * hours ago is refused, to be read again later. A record of another currency than the withdrawal's is left
 * out of it. A page holds at most the page's limit of withdrawals, the oldest first; its cursor is the
 * next withdrawal's id, and a cursor that is no withdrawal of the period is refused. One access token is
 * asked for a read, and used for every search of it ({@see PayPalSearchRead}).
 *
 * A search that needs an admin to act is refused `settingsNeeded`, with words that say what to do: PayPal
 * refusing it as not allowed (403, or 401 again with a new token; to confirm against the sandbox: that a
 * REST app without Transaction search is answered so), and a window holding more records than one read
 * takes. What passes by itself is refused `unavailable`: PayPal failing on its side, a period that ended
 * less than three hours ago.
 *
 * To confirm against PayPal's sandbox: that a capture's `transaction_id` in the search is the capture's
 * id a charge keeps, and a legacy subscription's payment the `txn_id` its notification gave; that
 * `fee_amount` is below nothing where PayPal kept a fee and above nothing where it gave one back, as it is
 * read here; which `transaction_status` a payment that changes the balance can carry, so a completed one
 * is not left out by its status; and what PayPal answers a REST app without Transaction search.
 */
final readonly class PayPalReading
{
    /** How long after a transaction PayPal documents it may first show in the search, in seconds. */
    public const int SHOWN_AFTER_SECONDS = 10_800;

    /** The most days one search may span, as PayPal documents it. */
    public const int WINDOW_DAYS = 31;

    /** The most windows read back before a period for the withdrawal before its first. */
    public const int WINDOWS_BACK = 13;

    /** The most pages read of one window, at 500 records a page. */
    private const int PAGES_PER_WINDOW = 20;

    /** The event codes of a withdrawal from the balance to the bank. */
    private const string WITHDRAWAL = '/^T040[0-3]\z/';

    /** The event codes of money taken back from the balance: a payment reversed or refunded, a chargeback, its reversal and its reimbursement. */
    private const array RETURNED = ['T1106', 'T1107', 'T1120', 'T1201', 'T1202', 'T1205'];

    /** The event codes of a fee reversed or refunded, which lower the fees by their amount. */
    private const array FEES_BACK = ['T1108', 'T1109'];

    /**
     * The event codes on which a record's own fee is expected above nothing, given back: a payment reversed
     * or refunded, a chargeback reversed, a fee reversed or refunded. On every other code a fee is expected
     * below nothing, kept. To confirm against the sandbox: the sign on a reversal and a chargeback.
     */
    private const array FEE_GIVEN_BACK = ['T1106', 'T1107', 'T1120', 'T1202', 'T1108', 'T1109'];

    /** The status PayPal's search gives a transaction that completed. */
    private const string COMPLETED = 'S';

    /**
     * @param  PayPalApi  $api  PayPal's REST API.
     * @param  ClockInterface  $clock  The time now, against which a period's end is held.
     * @param  LoggerInterface  $log  The plugin's log.
     */
    public function __construct(
        private PayPalApi $api,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * One page of the withdrawals made over a period, each with what it carried.
     *
     * @param  PaymentPeriodRequest  $request  The period and the page.
     * @param  PayPalSettings  $settings  The settings.
     * @return PaymentSettlementPage|Refusal A refusal with code `invalidArgument` for a cursor it did not give;
     *                                       `settingsNeeded` for a search PayPal does not allow, or a
     *                                       window past the pages one read takes; `unavailable` for a
     *                                       period that ended less than three hours ago, settings that
     *                                       are not complete, or PayPal failing the search on its side.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When its answer is past the size limit.
     * @throws PluginNonsense When an answer is not of the shape PayPal documents.
     */
    public function settlements(PaymentPeriodRequest $request, PayPalSettings $settings): PaymentSettlementPage|Refusal
    {
        if ($request->until > $this->clock->now()->modify('-'.self::SHOWN_AFTER_SECONDS.' seconds')) {
            return new Refusal(RefusalCode::Unavailable, 'PayPal shows a transaction up to three hours after it, so the period is read again later.', 'The period ended less than three hours ago.');
        }
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return $refused;
        }
        $search = PayPalSearchRead::begin($this->api, $settings);
        if ($search instanceof Refusal) {
            return $search;
        }
        $page = $this->page($request, $search);
        $search->report($this->log);

        return $page;
    }

    /**
     * The page, read with one search of the read.
     *
     * @param  PaymentPeriodRequest  $request  The period and the page.
     * @param  PayPalSearchRead  $search  The read.
     * @return PaymentSettlementPage|Refusal As {@see settlements()}.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When its answer is past the size limit.
     * @throws PluginNonsense When an answer is not of the shape PayPal documents.
     */
    private function page(PaymentPeriodRequest $request, PayPalSearchRead $search): PaymentSettlementPage|Refusal
    {
        $timeline = $this->read($search, $request->from, $request->until);
        if ($timeline instanceof Refusal) {
            return $timeline;
        }
        $withdrawals = array_values(array_filter($timeline, static fn (array $record): bool => self::isWithdrawal($record) && $record['at'] >= $request->from && $record['at'] < $request->until));
        $start = 0;
        if ($request->page->cursor !== null) {
            $start = array_search($request->page->cursor, array_column($withdrawals, 'id'), true);
            if ($start === false) {
                return new Refusal(RefusalCode::InvalidArgument, 'That page is not one this plugin gave.', 'The cursor is not a withdrawal of the period.');
            }
        }
        $limit = $request->page->limit;
        $settlements = [];
        $windowsBack = 0;
        foreach (array_slice($withdrawals, $start, $limit) as $withdrawal) {
            $carried = $this->carried($search, $timeline, $windowsBack, $withdrawal, $request->from);
            if ($carried instanceof Refusal) {
                return $carried;
            }
            $settlements[] = self::settled($withdrawal, $carried, $search);
        }

        return new PaymentSettlementPage($settlements, $withdrawals[$start + $limit]['id'] ?? null);
    }

    /**
     * The records of a currency a withdrawal carried: those after the withdrawal of its currency before it,
     * in order, up to it. The windows before the period are read back one by one, and added to the front of
     * the timeline, while none of them holds that withdrawal before it and fewer than
     * {@see WINDOWS_BACK} are read.
     *
     * @param  PayPalSearchRead  $search  The read.
     * @param  list<array{id: string, code: string, at: \DateTimeImmutable, amount: int, fee: int, currency: string, status: string}>  $timeline  Every record read, the oldest first; gains the windows read back.
     * @param  int  $windowsBack  How many windows before the period are read so far; counts those read here.
     * @param  array{id: string, code: string, at: \DateTimeImmutable, amount: int, fee: int, currency: string, status: string}  $withdrawal  The withdrawal.
     * @param  \DateTimeImmutable  $from  The period's first moment.
     * @return list<array{id: string, code: string, at: \DateTimeImmutable, amount: int, fee: int, currency: string, status: string}>|Refusal
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When its answer is past the size limit.
     * @throws PluginNonsense When an answer is not of the shape PayPal documents.
     */
    private function carried(PayPalSearchRead $search, array &$timeline, int &$windowsBack, array $withdrawal, \DateTimeImmutable $from): array|Refusal
    {
        while (true) {
            $index = array_search($withdrawal['id'], array_column($timeline, 'id'), true);
            if ($index === false) {
                throw new \LogicException('A withdrawal of the period is on the timeline.');
            }
            $carried = [];
            for ($at = $index - 1; $at >= 0; $at--) {
                $record = $timeline[$at];
                if ($record['currency'] !== $withdrawal['currency']) {
                    continue;
                }
                if (self::isWithdrawal($record)) {
                    return array_reverse($carried);
                }
                $carried[] = $record;
            }
            if ($windowsBack === self::WINDOWS_BACK) {
                $this->log->info('A PayPal withdrawal has no withdrawal of its currency before it in the windows read back, so what it carried starts there', ['withdrawalId' => $withdrawal['id'], 'windows' => self::WINDOWS_BACK]);

                return array_reverse($carried);
            }
            $until = $from->modify('-'.($windowsBack * self::WINDOW_DAYS).' days');
            $earlier = $this->read($search, $until->modify('-'.self::WINDOW_DAYS.' days'), $until);
            if ($earlier instanceof Refusal) {
                return $earlier;
            }
            $windowsBack++;
            $known = array_column($timeline, null, 'id');
            $timeline = [...array_values(array_filter($earlier, static fn (array $record): bool => ! self::seen($known, $record, $search))), ...$timeline];
        }
    }

    /**
     * A withdrawal as a payout, from what it carried.
     *
     * @param  array{id: string, code: string, at: \DateTimeImmutable, amount: int, fee: int, currency: string, status: string}  $withdrawal  The withdrawal.
     * @param  list<array{id: string, code: string, at: \DateTimeImmutable, amount: int, fee: int, currency: string, status: string}>  $carried  What it carried, of its currency.
     * @param  PayPalSearchRead  $search  The read, which notes a fee of a sign not expected and a payment not completed.
     *
     * @throws PluginNonsense When it does not add up, which it always does.
     */
    private static function settled(array $withdrawal, array $carried, PayPalSearchRead $search): PaymentSettlement
    {
        $gross = 0;
        $returned = 0;
        $fees = self::feeOf($withdrawal, $search);
        $charges = [];
        foreach ($carried as $record) {
            $fees += self::feeOf($record, $search);
            $family = substr($record['code'], 0, 3);
            if ($family === 'T00' && $record['amount'] > 0) {
                if ($record['status'] !== self::COMPLETED) {
                    $search->noteOtherStatus($record['status']);

                    continue;
                }
                $gross += $record['amount'];
                $charges[] = $record['id'];
            } elseif (in_array($record['code'], self::RETURNED, true)) {
                $returned -= $record['amount'];
            } elseif ($family === 'T01' || in_array($record['code'], self::FEES_BACK, true)) {
                $fees -= $record['amount'];
            }
        }
        $returned = max(0, $returned);
        $fees = max(0, $fees);
        $net = -$withdrawal['amount'];
        $adjusted = $net - $gross + $returned + $fees;
        $currency = $withdrawal['currency'];

        return new PaymentSettlement(
            $withdrawal['id'],
            $withdrawal['at'],
            new Money($gross, $currency),
            new Money($fees, $currency),
            new Money($net, $currency),
            array_values(array_unique($charges)),
            $returned === 0 ? null : new Money($returned, $currency),
            $adjusted === 0 ? null : new Money($adjusted, $currency),
        );
    }

    /**
     * What a record's own fee adds to the fees: its `fee_amount`, the sign turned, so a fee kept is above
     * nothing and a fee given back below. A fee of the sign not expected for its event code is noted for the
     * read's warning, and kept in the arithmetic.
     *
     * @param  array{id: string, code: string, at: \DateTimeImmutable, amount: int, fee: int, currency: string, status: string}  $record  The record.
     * @param  PayPalSearchRead  $search  The read.
     */
    private static function feeOf(array $record, PayPalSearchRead $search): int
    {
        if (in_array($record['code'], self::FEE_GIVEN_BACK, true) ? $record['fee'] < 0 : $record['fee'] > 0) {
            $search->noteOddFee($record['code']);
        }

        return -$record['fee'];
    }

    /**
     * Every record that changed the balance over a time, read in windows of at most
     * {@see WINDOW_DAYS} days and every page of each, in order by time and then by id, each once: a
     * record given again, on another page or in another window, is the first.
     *
     * @param  PayPalSearchRead  $search  The read.
     * @param  \DateTimeImmutable  $from  The first moment.
     * @param  \DateTimeImmutable  $until  The moment after the last.
     * @return list<array{id: string, code: string, at: \DateTimeImmutable, amount: int, fee: int, currency: string, status: string}>|Refusal
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When its answer is past the size limit.
     * @throws PluginNonsense When an answer is not of the shape PayPal documents.
     */
    private function read(PayPalSearchRead $search, \DateTimeImmutable $from, \DateTimeImmutable $until): array|Refusal
    {
        $records = [];
        for ($start = $from; $start < $until; $start = $end) {
            $end = min($until, $start->modify('+'.self::WINDOW_DAYS.' days'));
            $pages = 1;
            for ($page = 1; $page <= $pages; $page++) {
                if ($page > self::PAGES_PER_WINDOW) {
                    return new Refusal(RefusalCode::SettingsNeeded, 'PayPal holds more transactions in 31 days than the plugin reads at once, so these payouts cannot be read. Compare them with PayPal\'s own reports by hand.', 'A window of the transaction search is read with at most '.self::PAGES_PER_WINDOW.' pages.');
                }
                $response = $search->search($start, $end, $page);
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
                $pages = $total;
                foreach ($details as $detail) {
                    $record = self::record($detail);
                    if (! self::seen($records, $record, $search)) {
                        $records[$record['id']] = $record;
                    }
                }
            }
        }
        $records = array_values($records);
        usort($records, static fn (array $one, array $other): int => [$one['at'], $one['id']] <=> [$other['at'], $other['id']]);

        return $records;
    }

    /**
     * Whether a record's id is already read; where the one read differs from it in amount or event code,
     * that is noted for the read's warning, and the one read first is kept.
     *
     * @param  array<string, array{id: string, code: string, at: \DateTimeImmutable, amount: int, fee: int, currency: string, status: string}>  $read  The records read, by id.
     * @param  array{id: string, code: string, at: \DateTimeImmutable, amount: int, fee: int, currency: string, status: string}  $record  The record.
     * @param  PayPalSearchRead  $search  The read.
     */
    private static function seen(array $read, array $record, PayPalSearchRead $search): bool
    {
        $first = $read[$record['id']] ?? null;
        if ($first === null) {
            return false;
        }
        if ($first['amount'] !== $record['amount'] || $first['code'] !== $record['code']) {
            $search->noteClash($first['code'], $record['code']);
        }

        return true;
    }

    /**
     * One record of the search.
     *
     * @param  array<array-key, mixed>|scalar|null  $detail  An item of `transaction_details`, as decoded.
     * @return array{id: string, code: string, at: \DateTimeImmutable, amount: int, fee: int, currency: string, status: string}
     *
     * @throws PluginNonsense When it is not of the shape PayPal documents.
     */
    public static function record(mixed $detail): array
    {
        $info = is_array($detail) && is_array($detail['transaction_info'] ?? null) ? $detail['transaction_info'] : [];
        $id = PayPalValues::id($info['transaction_id'] ?? null);
        $code = $info['transaction_event_code'] ?? null;
        $at = self::time($info['transaction_initiation_date'] ?? null);
        $amount = self::signed($info['transaction_amount'] ?? null);
        $fee = isset($info['fee_amount']) ? self::signed($info['fee_amount']) : null;
        if ($id === null || ! is_string($code) || preg_match('/^T\d{4}\z/', $code) !== 1 || $at === null || $amount === null
            || (isset($info['fee_amount']) && ($fee === null || $fee->currency !== $amount->currency))) {
            throw new PluginNonsense('A transaction of PayPal\'s search does not carry its id, its event code, its time and its amount.');
        }

        $status = $info['transaction_status'] ?? null;

        return ['id' => $id, 'code' => $code, 'at' => $at, 'amount' => $amount->amount, 'fee' => $fee === null ? 0 : $fee->amount, 'currency' => $amount->currency,
            'status' => is_string($status) && preg_match('/^[A-Za-z]{1,2}\z/', $status) === 1 ? $status : ''];
    }

    /**
     * An amount PayPal wrote, `{currency_code, value}`, in minor units with its sign; null when it is not one.
     *
     * @param  array<array-key, mixed>|scalar|null  $amount  The amount, as decoded.
     */
    private static function signed(mixed $amount): ?Money
    {
        $money = PayPalValues::money($amount);
        if ($money === null || ! is_array($amount)) {
            return null;
        }

        return str_starts_with((string) $amount['value'], '-') ? $money->negated() : $money;
    }

    /**
     * A time the search wrote: ISO 8601, its offset with or without a colon, as PayPal's samples write it;
     * null when it is not one.
     *
     * @param  array<array-key, mixed>|scalar|null  $time  The value, as decoded.
     */
    private static function time(mixed $time): ?\DateTimeImmutable
    {
        if (is_string($time) && preg_match('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?)([+-]\d{2})(\d{2})\z/', $time, $parts) === 1) {
            $time = $parts[1].$parts[2].':'.$parts[3];
        }

        return PayPalValues::time($time);
    }

    /**
     * Whether a record is a withdrawal from the balance to the bank.
     *
     * @param  array{id: string, code: string, at: \DateTimeImmutable, amount: int, fee: int, currency: string, status: string}  $record  The record.
     */
    private static function isWithdrawal(array $record): bool
    {
        return preg_match(self::WITHDRAWAL, $record['code']) === 1;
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

        return new Refusal(RefusalCode::Unavailable, "PayPal could not search the account's transactions (status {$response->status}, {$issue}). It is tried again later.", 'The payment company refused the call.');
    }
}
