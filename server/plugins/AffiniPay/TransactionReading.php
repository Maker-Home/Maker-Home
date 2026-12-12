<?php

declare(strict_types=1);

namespace Plugins\AffiniPay;

use App\Contracts\Capabilities\PaymentPeriodRequest;
use App\Contracts\Capabilities\PaymentTransaction;
use App\Contracts\Capabilities\PaymentTransactionPage;
use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\PluginNonsense;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentTransactionType;
use App\Support\Integrations\PaymentFields;
use App\Support\Refusal;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The charges and refunds the gateway made over a period, one by one, read for the core's reconciliation
 * (docs/design.md PAY-14) from its search of transactions (`GET /v1/transactions`), a page at a time. The
 * gateway reports no payout to the bank and no fee, so this list is all it gives to set beside the ledger.
 * It only reads.
 *
 * One call asks one page: `start_date` and `end_date` the period's ends in UTC, written as the reference
 * writes a moment, `page` and `page_size`, and `order_by` `created`; no `account_id`, so every card
 * account of the merchant is read. The size asked is half the limit, at most half the reference's 100 and
 * never less than one, since one record can report two transactions (a charge taken and then voided), and
 * a page never reports more than the limit. The cursor names the next page's number and how many records
 * the pages read so far held. A page follows while those hold fewer than the search's `total_entries`, or,
 * where the search gives no total, while the last page held any; an empty page ends the period. So a
 * gateway that answers pages smaller than asked loses nothing: the next page follows what came back, not
 * the size asked. Only a transaction created at or after the period's start and before its end is
 * reported, since the reference does not say whether its dates are inclusive (to confirm), at the moment
 * it was created.
 *
 * Each record is read as the plugin reads a charge ({@see GatewayRecords::standing()}). A charge that
 * succeeded and was taken is a charge; a hold not taken, a hold let go and a failed charge are nothing. A
 * charge taken and then voided is a charge, and its void a refund of it ({@see GatewayRecords::voidedRefund()}).
 * A refund that succeeded is a refund of the charge it names (`charge_id`, to confirm that every refund
 * gives one); a credit (`CREDIT`) that succeeded is a refund that names no charge. A pending one is not
 * reported, and the call counts them in one warning. The period still counts as read, so one still pending
 * a week after its period ended is skipped for good: the reading never stalls on one transaction, and the
 * reconciliation shows a ledger payment that has no transaction at the company, so nothing is lost from
 * sight. A record of a type the plugin does not know is not reported, and one warning names the type. The system's own id is
 * reported where the record carries it as a charge this system made does, in its `data`. Nothing of a
 * record's `method` is read, and the log names codes and counts, never an amount, an id or a payer.
 *
 * A period that ended less than seven days ago is refused `unavailable`, so a transaction still pending is
 * read once it has settled (to confirm how long one stays pending). The key refused (401) or not allowed
 * (403), and settings an admin must complete, are refused `settingsNeeded`; the gateway over its rate (429)
 * or failing on its side is `unavailable`, and so is any other refusal, with its code in the detail.
 */
final readonly class TransactionReading
{
    /** How long after a period ends it is first read, in seconds: a week, for its pending transactions to settle. */
    public const int SETTLED_AFTER_SECONDS = 604_800;

    /** The most transactions the gateway answers in one page. */
    public const int PAGE_SIZE_MAX = 100;

    /** The highest page number a cursor names. */
    private const int LAST_PAGE = 999_999;

    /** A cursor this plugin gives: the next page's number, from 2, and how many records the pages before it held. */
    private const string CURSOR_FORM = '/^([1-9]\d{0,5}):([1-9]\d{0,8})\z/';

    /** How the reference writes a moment in a search: UTC, to the millisecond. */
    private const string MOMENT = 'Y-m-d\TH:i:s.v\Z';

    /** What a type the plugin does not know is named by in the log, where it is of the reference's form. */
    private const string TYPE_FORM = '/^[A-Z_]{1,40}\z/';

    /**
     * @param  GatewayApi  $api  The gateway's API.
     * @param  ClockInterface  $clock  The time now, against which a period's end is held.
     * @param  LoggerInterface  $log  The plugin's log.
     */
    public function __construct(
        private GatewayApi $api,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * One page of the charges and refunds made over a period.
     *
     * @param  PaymentPeriodRequest  $request  The period and the page.
     * @param  AffiniPaySettings  $settings  The settings, read once for the call.
     * @return PaymentTransactionPage|Refusal A refusal with code `invalidArgument` for a cursor it did not give;
     *                                        `settingsNeeded` for settings not complete, or a key the
     *                                        gateway refused; `unavailable` for a period that ended less
     *                                        than seven days ago, or the gateway not answering the search.
     *
     * @throws PluginTimedOut When the gateway cannot be reached in time.
     * @throws PluginFailure When its answer is past the size limit.
     * @throws PluginNonsense When a record is not of the shape the reference gives.
     */
    public function page(PaymentPeriodRequest $request, AffiniPaySettings $settings): PaymentTransactionPage|Refusal
    {
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return new Refusal(RefusalCode::SettingsNeeded, $refused->message, $refused->devMessage);
        }
        $cursor = self::cursorOf($request->page->cursor);
        if ($cursor === null) {
            return new Refusal(RefusalCode::InvalidArgument, 'That is not a page of the payment gateway\'s transactions.', 'The cursor is not a page number this plugin gave.');
        }
        if ($request->until > $this->clock->now()->modify('-'.self::SETTLED_AFTER_SECONDS.' seconds')) {
            return new Refusal(RefusalCode::Unavailable, 'The payment gateway\'s transactions for a period are read once its payments have settled, a week after it ends.', 'The period ended less than seven days ago.');
        }
        [$page, $readBefore] = $cursor;
        $size = max(1, intdiv(min($request->page->limit, self::PAGE_SIZE_MAX), 2));
        $utc = new \DateTimeZone('UTC');
        $response = $this->api->get('/v1/transactions', [
            'start_date' => $request->from->setTimezone($utc)->format(self::MOMENT),
            'end_date' => $request->until->setTimezone($utc)->format(self::MOMENT),
            'page' => $page,
            'page_size' => $size,
            'order_by' => 'created',
        ], (string) $settings->secretKey);
        if (! $response->succeeded()) {
            return $this->refusal($response);
        }
        $results = $response->body['results'] ?? null;
        if (! is_array($results) || ! array_is_list($results)) {
            throw new PluginNonsense('The payment gateway answered a search of transactions with no list of them.');
        }

        $transactions = [];
        $pending = 0;
        $unknown = [];
        $now = $this->clock->now();
        foreach ($results as $record) {
            if (! is_array($record) || array_is_list($record)) {
                throw new PluginNonsense('The payment gateway listed a transaction that is not one.');
            }
            /** @var array<string, mixed> $record A JSON object's keys are text. */
            $created = GatewayRecords::moment(GatewayRecords::text($record, 'created'));
            $type = $record['type'] ?? null;
            if ($created === null || ! is_string($type)) {
                throw new PluginNonsense('The payment gateway listed a transaction with no type or no moment it was made.');
            }
            if ($created < $request->from || $created >= $request->until) {
                continue;
            }
            $read = match ($type) {
                'CHARGE' => self::charge($record, $created, $now),
                'REFUND', 'CREDIT' => self::refund($record, $type, $created, $now),
                default => null,
            };
            if ($read === null) {
                $unknown[preg_match(self::TYPE_FORM, $type) === 1 ? $type : 'unreadable'] = true;

                continue;
            }
            if ($read === PaymentOutcome::Pending) {
                // Skipped for good and counted in the warning; the reconciliation shows its ledger payment with no transaction.
                $pending++;

                continue;
            }
            array_push($transactions, ...$read);
        }
        $this->sayLeftOut($pending, array_keys($unknown));
        $total = $response->body['total_entries'] ?? null;
        $read = $readBefore + count($results);
        $more = $results !== [] && $page < self::LAST_PAGE && (! is_int($total) || $read < $total);

        return new PaymentTransactionPage($transactions, $more ? ($page + 1).':'.$read : null);
    }

    /**
     * The page a cursor names and how many records the pages before it held: the first page and none for
     * no cursor, or the two it gives, its page from 2 to {@see LAST_PAGE}; null for a cursor this plugin
     * did not give.
     *
     * @param  ?string  $cursor  The cursor.
     * @return ?array{0: int, 1: int}
     */
    private static function cursorOf(?string $cursor): ?array
    {
        if ($cursor === null) {
            return [1, 0];
        }
        if (preg_match(self::CURSOR_FORM, $cursor, $found) !== 1 || (int) $found[1] < 2) {
            return null;
        }

        return [(int) $found[1], (int) $found[2]];
    }

    /**
     * What a charge reports: itself where it was taken and succeeded, with its void as a refund where it
     * was taken and then voided; nothing for a hold not taken, a hold let go or a failed charge; and
     * pending for one the gateway has not settled.
     *
     * @param  array<string, mixed>  $record  The transaction, as the gateway lists it.
     * @param  \DateTimeImmutable  $created  When it was made.
     * @param  \DateTimeImmutable  $now  The time now.
     * @return list<PaymentTransaction>|PaymentOutcome::Pending
     *
     * @throws PluginNonsense When it is not a charge the reference describes.
     */
    private static function charge(array $record, \DateTimeImmutable $created, \DateTimeImmutable $now): array|PaymentOutcome
    {
        $standing = GatewayRecords::standing($record, 'CHARGE', $now);
        if ($standing['outcome'] === PaymentOutcome::Pending) {
            return PaymentOutcome::Pending;
        }
        if ($standing['outcome'] !== PaymentOutcome::Succeeded || ! $standing['captured'] || $standing['amount']->amount === 0) {
            return [];
        }
        $read = [new PaymentTransaction($standing['id'], PaymentTransactionType::Charge, null, $standing['amount'], $created, self::reference($record))];
        $void = GatewayRecords::voidedRefund($record, $now);
        if ($void !== null && $void['amount']->amount > 0) {
            $read[] = new PaymentTransaction($void['id'], PaymentTransactionType::Refund, $void['chargeId'], $void['amount'], $void['at']);
        }

        return $read;
    }

    /**
     * What a refund or a credit reports: itself where it succeeded, a refund naming the charge it gave back
     * from, or for a credit none; nothing for one that failed or was voided; and pending for one the
     * gateway has not settled.
     *
     * @param  array<string, mixed>  $record  The transaction, as the gateway lists it.
     * @param  string  $type  `REFUND` or `CREDIT`.
     * @param  \DateTimeImmutable  $created  When it was made.
     * @param  \DateTimeImmutable  $now  The time now.
     * @return list<PaymentTransaction>|PaymentOutcome::Pending
     *
     * @throws PluginNonsense When it is not a transaction the reference describes.
     */
    private static function refund(array $record, string $type, \DateTimeImmutable $created, \DateTimeImmutable $now): array|PaymentOutcome
    {
        $standing = GatewayRecords::standing($record, $type, $now);
        if ($standing['outcome'] === PaymentOutcome::Pending) {
            return PaymentOutcome::Pending;
        }
        if ($standing['outcome'] !== PaymentOutcome::Succeeded || $standing['amount']->amount === 0) {
            return [];
        }
        $charge = $type === 'REFUND' ? GatewayRecords::text($record, 'charge_id') : null;

        return [new PaymentTransaction($standing['id'], PaymentTransactionType::Refund, $charge, $standing['amount'], $created, self::reference($record))];
    }

    /**
     * The system's own id a transaction carries, as the plugin reads it of a charge it made: in its
     * `data`, where it is of the system's form; null otherwise.
     *
     * @param  array<string, mixed>  $record  The transaction.
     */
    private static function reference(array $record): ?string
    {
        $data = $record['data'] ?? null;
        $reference = is_array($data) ? ($data[GatewayEvent::REFERENCE_KEY] ?? null) : null;

        return is_string($reference) && PaymentFields::isReference($reference) ? $reference : null;
    }

    /**
     * Say, once for the call, what of the page was not reported: how many were pending, and the types the
     * plugin does not know. Codes and counts alone.
     *
     * @param  int  $pending  How many were pending.
     * @param  list<string>  $unknown  The types it does not know.
     */
    private function sayLeftOut(int $pending, array $unknown): void
    {
        if ($pending > 0) {
            $this->log->warning('The payment gateway listed transactions still pending, which are not reported until they stand for good', ['pending' => $pending]);
        }
        if ($unknown !== []) {
            $this->log->warning('The payment gateway listed transactions of a type the plugin does not know, which are not reported', ['types' => $unknown]);
        }
    }

    /**
     * The refusal of a search the gateway did not answer: `settingsNeeded` for the key refused or not
     * allowed, `unavailable` for anything else, with the gateway's status and code in its detail.
     *
     * @param  GatewayResponse  $response  Its answer.
     */
    private function refusal(GatewayResponse $response): Refusal
    {
        $this->log->warning('The payment gateway did not answer a search of transactions', ['status' => $response->status, 'code' => $response->firstCode()]);
        if ($response->status === 401 || $response->status === 403) {
            return new Refusal(RefusalCode::SettingsNeeded, 'The payment gateway did not accept the secret key for reading its transactions. Enter the account\'s live secret key in the plugin\'s settings.', "The gateway answered with {$response->describe()}.");
        }

        return new Refusal(RefusalCode::Unavailable, 'The payment gateway could not list its transactions now.', "The gateway answered with {$response->describe()}.");
    }
}
