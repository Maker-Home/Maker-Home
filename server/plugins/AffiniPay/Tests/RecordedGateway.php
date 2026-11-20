<?php

declare(strict_types=1);

namespace Plugins\AffiniPay\Tests;

use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentOutcome;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Plugins\AffiniPay\AffiniPayPlugin;
use Plugins\AffiniPay\GatewayApi;
use Psr\Clock\ClockInterface;

/**
 * The payment gateway as its API reference documents it, faked in Laravel's HTTP client and kept in
 * memory: the merchant (`GET /v1/merchant`), charges (`POST /v1/charges`) and their refunds, transactions
 * read by id and by `source_id`, saved cards (made from a one-time token, read, listed and filtered by
 * `reference`, deleted), events (`GET /v1/events/{id}`) and the search of transactions (`GET
 * /v1/transactions`, by `start_date` and `end_date`, a page at a time, in the order of `created`, at most
 * the size a test sets a page). Every call is made with the secret key as the
 * HTTP Basic user and no password, and any other key is answered 401 `not_authorized`. A refusal is the
 * reference's body, `messages` each with a `code`, at the status the reference gives for that code; a
 * second transaction under one `source_id` is 409 `resource_exists`. The account takes US dollars alone:
 * a charge in another currency is refused with `unsupported_currency`, and a refund in another currency
 * than its charge's with `currency_mismatch`, both before anything is done; a charge to a card account
 * that is not the merchant's is 404 `resource_not_found`.
 *
 * What the hosted fields would give is played by {@see issueToken()}: a one-time token for a test card
 * whose charges, and the refunds of them, end as a test chooses, as the reference's test cards do (4242
 * 4242 4242 4242 succeeds, 4000 0000 0000 0002 is declined). A token works once. A decline is answered
 * 422 with its code, and the failed transaction is kept under its `source_id`. The refunds of a charge
 * are held to what it took, all of them together, as the reference has it: in any number, up to the
 * amount of the charge. A test fails one request by its route once ({@see failNext()}), refused before
 * the gateway acts or acted on with its answer lost, and runs something of its own while one request is
 * on its way, before the gateway acts on it ({@see duringNext()}). Nothing leaves the process.
 *
 * What it plays that the reference does not confirm, each to be proven by a case of
 * {@see AffiniPaySandboxTest} once a test account exists, the plugin's list of what is still to confirm
 * (docs/design.md R365): the answer to a one-time token used or run out and to a deleted card (422
 * `no_payment_method`); which of `no_payment_method` and `resource_exists` the gateway answers first for a
 * used token under a `source_id` already taken; a read by `source_id` made just after a write that finds
 * nothing ({@see $sourceReadsMissed}); a declined charge's transaction kept under its `source_id`, and a
 * declined refund's; that a refund keeps its `source_id`, so a second refund under one is refused with
 * `resource_exists` and gives back nothing more; which of `refund_exceeds_transaction` and `resource_exists`
 * it answers first for a refund asked again; a refund refused for its charge's status (422
 * `not_valid_for_transaction_status`) and its amounts (422 `invalid_data`); `test_mode` and
 * `merchant_accounts` on the merchant; a transaction read by its id (`GET /v1/transactions/{id}`) and a
 * card read by its id (`GET /v1/cards/{id}`); that the list of cards is filtered by `reference`; that an
 * event is answered by its id with its record as it stood when the event was made, and not as the record
 * now stands; that every transaction names its `currency`, and the currency codes; whether the search's
 * dates are inclusive (played here as including both ends), that its paging by page number is steady, and
 * what it answers a key without the right to search (played here as 403); a card's `reference` of
 * at most 64 characters; the frame host of the hosted fields and the host their script calls to make a
 * token, which the hosted fields page does not name ({@see AffiniPayPlugin::checkoutHosts()}); and every
 * answer at 429.
 */
final class RecordedGateway
{
    /** The account's secret key. */
    public const string SECRET_KEY = 'sk_test_1aB2cD3eF4gH5iJ6kL7mN8oP';

    /** The account's public key. */
    public const string PUBLIC_KEY = 'm_test_9zY8xW7vU6tS5rQ4';

    /** The decline code the gateway answers for each reason, from its reference's list of messages. */
    public const array DECLINE_FOR = [
        'tryAgainLater' => 'card_declined_insufficient_funds',
        'neverWorks' => 'card_declined_no_account',
        'payerMustAct' => 'card_expired',
        'companyFault' => 'card_declined_processing_error',
    ];

    /** The HTTP client, faked. */
    public readonly Factory $http;

    /** Whether every request fails to connect. */
    public bool $unreachable = false;

    /** Whether every request is answered 500 `server_error`. */
    public bool $failing = false;

    /** The status every request that writes is answered with, its code `server_error` at 500 and above and `rate_limited` below; null to answer each as the reference does. */
    public ?int $writesAnswered = null;

    /** How many reads by `source_id` still to answer as finding nothing, as a read made just before the transaction is kept would. */
    public int $sourceReadsMissed = 0;

    /** Whether the list of cards ignores its `reference` filter, listing every card. */
    public bool $cardFilterIgnored = false;

    /** The currency every transaction made from now on is answered in; an empty text for none named; null for the one asked. */
    public ?string $currencyAnswered = null;

    /** Whether the search of transactions answers every transaction, whatever its dates. */
    public bool $searchDatesIgnored = false;

    /** The most transactions the search answers a page, whatever size is asked; null for the size asked. */
    public ?int $searchPageSizeServed = null;

    /** The merchant's card account, the one a charge goes to when it names none. */
    public const string ACCOUNT_ID = 'acct_1aB2cD3e';

    /** @var array<string, mixed> What a test changes of the merchant the gateway answers, as its mode or its accounts. */
    public array $merchantChanges = [];

    /** The most characters the gateway keeps as a saved card's `reference`. */
    public const int CARD_REFERENCE_MAX_LENGTH = 64;

    /** @var array<string, array{status: ?int, code: ?string}> The routes whose next request fails, each refused at a status with a code (none: a body that is not the gateway's) before it acts, or, with no status, acted on and its answer lost. */
    private array $failures = [];

    /** @var array<string, \Closure(): void> What runs while the next request of a route is on its way, before the gateway acts on it. */
    private array $during = [];

    /** @var array<string, array{outcome: string, refunds: string, used: bool, refusedAtSaving: ?string}> Every one-time token issued, by its id. */
    private array $tokens = [];

    /** @var array<string, array<string, mixed>> Every card saved, by its id. */
    private array $cards = [];

    /** @var array<string, string> The outcome of each saved card's charges, by its id. */
    private array $cardOutcomes = [];

    /** @var array<string, string> The outcome of the refunds of each saved card's charges, by its id. */
    private array $cardRefunds = [];

    /** @var array<string, string> The outcome of the refunds of each charge, by the charge's id. */
    private array $chargeRefunds = [];

    /** @var array<string, true> The cards deleted. */
    private array $deleted = [];

    /** @var array<string, array<string, mixed>> Every transaction, by its id. */
    private array $transactions = [];

    /** @var array<string, string> The id of the transaction made under each `source_id`. */
    private array $bySource = [];

    /** @var array<string, int> How many times money was taken under each `source_id`. */
    private array $taken = [];

    /** @var array<string, int> How many times money was given back, or began to be, under each refund's `source_id`. */
    private array $givenBack = [];

    /** @var array<string, array<string, mixed>> Every event, by its id. */
    private array $events = [];

    /** How many ids it gave out. */
    private int $issued = 0;

    /**
     * Fake the client.
     *
     * @param  ClockInterface  $clock  The time its records carry.
     */
    public function __construct(private readonly ClockInterface $clock)
    {
        $this->http = new Factory;
        $this->http->fake(fn (Request $request): mixed => $this->answer($request));
    }

    /**
     * A one-time token for a test card, as the hosted fields give one.
     *
     * @param  PaymentOutcome  $outcome  How a charge to it, or to the card saved from it, ends.
     * @param  ?PaymentFailureReason  $reason  Why, when it fails.
     * @param  ?string  $refusedAtSaving  The code the gateway refuses to save it as a card with; null when it saves.
     * @param  PaymentOutcome  $refundOutcome  How a refund of a charge to it, or to the card saved from it, ends.
     * @param  ?PaymentFailureReason  $refundReason  Why, when the refund fails.
     */
    public function issueToken(PaymentOutcome $outcome = PaymentOutcome::Succeeded, ?PaymentFailureReason $reason = null, ?string $refusedAtSaving = null, PaymentOutcome $refundOutcome = PaymentOutcome::Succeeded, ?PaymentFailureReason $refundReason = null): string
    {
        $id = $this->newId('tok');
        $this->tokens[$id] = ['outcome' => $reason->value ?? $outcome->value, 'refunds' => $refundReason->value ?? $refundOutcome->value, 'used' => false, 'refusedAtSaving' => $refusedAtSaving];

        return $id;
    }

    /**
     * Fail the next request of a route once: refused at a status before the gateway acts on it, or, with
     * no status, acted on and its answer lost on the way back, as a dropped connection loses it.
     *
     * @param  string  $route  The method and the path, a `*` standing for one segment, as in `DELETE /v1/cards/*`.
     * @param  ?int  $status  The status it is refused at; null to act and lose the answer.
     * @param  ?string  $code  The code of the refusal's message; null for a body that is not the gateway's, as a proxy's is.
     */
    public function failNext(string $route, ?int $status = null, ?string $code = 'server_error'): void
    {
        $this->failures[$route] = ['status' => $status, 'code' => $code];
    }

    /**
     * Run something while the next request of a route is on its way, before the gateway acts on it, as
     * a second call made at the same moment does.
     *
     * @param  string  $route  The method and the path, a `*` standing for one segment.
     * @param  \Closure(): void  $meanwhile  What runs.
     */
    public function duringNext(string $route, \Closure $meanwhile): void
    {
        $this->during[$route] = $meanwhile;
    }

    /**
     * Answer a read by a `source_id` with another transaction, as a gateway that confused two would.
     *
     * @param  string  $sourceId  The `source_id` read.
     * @param  string  $transactionId  The transaction it is answered with.
     */
    public function answerSourceWith(string $sourceId, string $transactionId): void
    {
        $this->bySource[$sourceId] = $transactionId;
    }

    /**
     * Keep a transaction as a test writes it whole, as one made in the gateway's dashboard, by another
     * application or long ago is: its id given where it names none, and its fields as written.
     *
     * @param  array<string, mixed>  $transaction  The transaction.
     * @return array<string, mixed>
     */
    public function keep(array $transaction): array
    {
        $id = is_string($transaction['id'] ?? null) ? $transaction['id'] : $this->newId('txn');

        return $this->transactions[$id] = ['id' => $id, ...$transaction];
    }

    /**
     * How many saved cards it holds, deleted ones left out.
     */
    public function cardsHeld(): int
    {
        return count(array_diff_key($this->cards, $this->deleted));
    }

    /**
     * Keep a transaction no call of this system made, as a refund or a charge made in the gateway's
     * dashboard or by another application of the account is: with no `source_id` and nothing in its `data`.
     *
     * @param  string  $type  CHARGE or REFUND.
     * @param  int  $amount  Its amount, in cents.
     * @param  array<string, mixed>  $more  Its other fields, such as a refund's `charge_id`.
     * @return array<string, mixed>
     */
    public function madeElsewhere(string $type, int $amount, array $more = []): array
    {
        return $this->transaction($type, $amount, $type === 'CHARGE' ? 'AUTHORIZED' : 'COMPLETED', null, [], ['auto_capture' => true, ...$more]);
    }

    /**
     * How many times money was given back, or began to be, under a refund's `source_id`.
     *
     * @param  string  $sourceId  The system's own id for the refund.
     */
    public function timesGivenBack(string $sourceId): int
    {
        return $this->givenBack[$sourceId] ?? 0;
    }

    /**
     * How many times money was taken under a `source_id`.
     *
     * @param  string  $sourceId  The system's own id.
     */
    public function timesTaken(string $sourceId): int
    {
        return $this->taken[$sourceId] ?? 0;
    }

    /**
     * The transaction made under a `source_id`, as the gateway holds it.
     *
     * @param  string  $sourceId  The system's own id.
     * @return ?array<string, mixed>
     */
    public function transactionBySource(string $sourceId): ?array
    {
        $id = $this->bySource[$sourceId] ?? null;

        return $id === null ? null : $this->transactions[$id];
    }

    /**
     * A saved card, as the gateway holds it; null when it holds none, or deleted it.
     *
     * @param  string  $id  The card's id.
     * @return ?array<string, mixed>
     */
    public function card(string $id): ?array
    {
        return isset($this->deleted[$id]) ? null : ($this->cards[$id] ?? null);
    }

    /**
     * Change a transaction as the gateway would by itself, such as when it settles.
     *
     * @param  string  $id  The transaction's id.
     * @param  array<string, mixed>  $changes  The fields it changes.
     */
    public function change(string $id, array $changes): void
    {
        $this->transactions[$id] = [...$this->transactions[$id], ...$changes, 'modified' => $this->now()];
    }

    /**
     * Change a saved card as its account updater would, and answer it.
     *
     * @param  string  $id  The card's id.
     * @param  array<string, mixed>  $changes  The fields it changes.
     * @return array<string, mixed>
     */
    public function changeCard(string $id, array $changes): array
    {
        $this->cards[$id] = [...$this->cards[$id], ...$changes, 'modified' => $this->now()];

        return $this->cards[$id];
    }

    /**
     * Keep an event about a record, as the gateway keeps one when the record changes, and answer it as
     * the gateway posts it. An event kept already under its id is answered as kept.
     *
     * @param  string  $id  The event's id.
     * @param  string  $type  Its type.
     * @param  array<string, mixed>  $data  The record it is about.
     * @return array<string, mixed>
     */
    public function recordEvent(string $id, string $type, array $data): array
    {
        return $this->events[$id] ??= ['id' => $id, 'type' => $type, 'created' => $this->now(), 'data' => $data];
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
     * The requests by one method to one path, in order.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, without its query.
     * @return list<Request>
     */
    public function requestsTo(string $method, string $path): array
    {
        return array_values(array_filter($this->requests(), static fn (Request $request): bool => $request->method() === $method && strtok($request->url(), '?') === GatewayApi::ADDRESS.$path));
    }

    /**
     * The answer to one request, as the reference gives it.
     *
     * @param  Request  $request  The request.
     */
    private function answer(Request $request): mixed
    {
        if ($this->unreachable) {
            return self::lost($request);
        }
        if (! $request->hasHeader('Authorization', 'Basic '.base64_encode(self::SECRET_KEY.':'))) {
            return self::refused(401, 'not_authorized');
        }
        if ($this->failing) {
            return self::refused(500, 'server_error');
        }
        if ($this->writesAnswered !== null && $request->method() !== 'GET') {
            return self::refused($this->writesAnswered, $this->writesAnswered >= 500 ? 'server_error' : 'rate_limited');
        }
        $url = (string) parse_url($request->url(), PHP_URL_PATH);
        $route = $request->method().' '.$url;
        $meanwhile = $this->takeOnce($this->during, $route);
        if ($meanwhile !== null) {
            $meanwhile();
        }
        $failure = $this->takeOnce($this->failures, $route);
        if ($failure !== null && $failure['status'] !== null) {
            return $failure['code'] === null
                ? Factory::response('<html><body>Refused</body></html>', $failure['status'], ['Content-Type' => 'text/html'])
                : self::refused($failure['status'], $failure['code']);
        }
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $body = $request->isJson() ? $request->data() : [];

        $answer = match (true) {
            $route === 'GET /v1/transactions' => $this->search($query),
            $route === 'GET /v1/merchant' => self::json(array_filter([...['id' => 'merch_1aB2cD3e', 'name' => 'A sample merchant', 'status' => 'ACTIVE', 'test_mode' => true, 'merchant_accounts' => [['id' => self::ACCOUNT_ID, 'name' => 'Operating', 'currency' => 'USD']]], ...$this->merchantChanges], static fn (mixed $value): bool => $value !== null)),
            $route === 'GET /v1/transactions/source-id' => $this->bySourceAnswer(is_string($query['id'] ?? null) ? $query['id'] : ''),
            $route === 'POST /v1/charges' => $this->charged($body),
            $route === 'GET /v1/cards' => $this->cardList($query),
            $route === 'POST /v1/cards' => $this->saved($body),
            preg_match('#^POST /v1/charges/([^/]+)/refund$#', $route, $match) === 1 => $this->refunded($match[1], $body),
            preg_match('#^GET /v1/transactions/([^/]+)$#', $route, $match) === 1 => isset($this->transactions[$match[1]]) ? self::json($this->transactions[$match[1]]) : self::refused(404, 'resource_not_found'),
            preg_match('#^GET /v1/cards/([^/]+)$#', $route, $match) === 1 => $this->card($match[1]) !== null ? self::json((array) $this->card($match[1])) : self::refused(404, 'resource_not_found'),
            preg_match('#^DELETE /v1/cards/([^/]+)$#', $route, $match) === 1 => $this->cardDeleted($match[1]),
            preg_match('#^GET /v1/events/([^/]+)$#', $route, $match) === 1 => isset($this->events[$match[1]]) ? self::json($this->events[$match[1]]) : self::refused(404, 'resource_not_found'),
            default => self::refused(404, 'resource_not_found'),
        };

        return $failure !== null ? self::lost($request) : $answer;
    }

    /**
     * Take the entry of the first route that names a request, once: it is gone after.
     *
     * @template T
     *
     * @param  array<string, T>  $entries  The entries, by route.
     * @param  string  $route  The request's method and path.
     * @return T|null
     */
    private function takeOnce(array &$entries, string $route): mixed
    {
        foreach ($entries as $pattern => $entry) {
            [$method, $path] = explode(' ', $pattern, 2);
            if (preg_match('#^'.preg_quote($method, '#').' '.str_replace('\\*', '[^/]+', preg_quote($path, '#')).'$#', $route) === 1) {
                unset($entries[$pattern]);

                return $entry;
            }
        }

        return null;
    }

    /**
     * The answer to a read by `source_id`.
     *
     * @param  string  $sourceId  The id.
     */
    private function bySourceAnswer(string $sourceId): mixed
    {
        $id = $this->bySource[$sourceId] ?? null;
        if ($this->sourceReadsMissed > 0) {
            $this->sourceReadsMissed--;
            $id = null;
        }

        return $id === null ? self::refused(404, 'resource_not_found') : self::json($this->transactions[$id]);
    }

    /**
     * The answer to a charge: to a one-time token, which it uses up, or to a saved card.
     *
     * @param  array<array-key, mixed>  $body  The request's body.
     */
    private function charged(array $body): mixed
    {
        $method = is_string($body['method'] ?? null) ? $body['method'] : '';
        $amount = $body['amount'] ?? null;
        $sourceId = is_string($body['source_id'] ?? null) ? $body['source_id'] : null;
        if (! is_int($amount) || $amount < 1) {
            return self::refused(422, 'invalid_data');
        }
        if (($body['account_id'] ?? self::ACCOUNT_ID) !== self::ACCOUNT_ID) {
            return self::refused(404, 'resource_not_found');
        }
        if (($body['currency'] ?? 'USD') !== 'USD') {
            return self::refused(422, 'unsupported_currency');
        }
        if ($sourceId !== null && isset($this->bySource[$sourceId])) {
            return self::refused(409, 'resource_exists');
        }
        if (isset($this->tokens[$method]) && ! $this->tokens[$method]['used']) {
            $this->tokens[$method]['used'] = true;
            $outcome = $this->tokens[$method]['outcome'];
            $refunds = $this->tokens[$method]['refunds'];
            $cardMethod = ['type' => 'card', 'number' => '************4242', 'card_type' => 'VISA', 'exp_month' => 12, 'exp_year' => (int) $this->clock->now()->format('Y') + 3];
        } elseif (isset($this->cards[$method]) && ! isset($this->deleted[$method])) {
            $outcome = $this->cardOutcomes[$method];
            $refunds = $this->cardRefunds[$method];
            $cardMethod = $this->cards[$method];
        } else {
            return self::refused(422, 'no_payment_method');
        }
        $decline = self::DECLINE_FOR[$outcome] ?? null;
        $autoCapture = ($body['auto_capture'] ?? true) !== false;
        $transaction = $this->transaction('CHARGE', $amount, match (true) {
            $decline !== null => 'FAILED',
            $outcome === 'pending' => 'PENDING',
            default => 'AUTHORIZED',
        }, $sourceId, $body, ['auto_capture' => $autoCapture, 'amount_refunded' => 0, 'method' => $cardMethod, 'failure_code' => $decline]);
        $this->chargeRefunds[$transaction['id']] = $refunds;
        if ($decline !== null) {
            return self::refused(422, $decline, $transaction['id']);
        }
        if ($sourceId !== null) {
            $this->taken[$sourceId] = ($this->taken[$sourceId] ?? 0) + 1;
        }

        return self::json($transaction);
    }

    /**
     * The answer to a refund of a charge, in full or in part.
     *
     * @param  string  $id  The charge's id.
     * @param  array<array-key, mixed>  $body  The request's body.
     */
    private function refunded(string $id, array $body): mixed
    {
        $charge = $this->transactions[$id] ?? null;
        $amount = $body['amount'] ?? null;
        $sourceId = is_string($body['source_id'] ?? null) ? $body['source_id'] : null;
        if ($charge === null || $charge['type'] !== 'CHARGE') {
            return self::refused(404, 'resource_not_found');
        }
        if ($sourceId !== null && isset($this->bySource[$sourceId])) {
            return self::refused(409, 'resource_exists');
        }
        if (($body['currency'] ?? $charge['currency']) !== $charge['currency']) {
            return self::refused(422, 'currency_mismatch');
        }
        if (! in_array($charge['status'], ['AUTHORIZED', 'COMPLETED'], true)) {
            return self::refused(422, 'not_valid_for_transaction_status');
        }
        if (! is_int($amount) || $amount < 1 || $charge['amount'] < $charge['amount_refunded'] + $amount) {
            return self::refused(422, 'refund_exceeds_transaction');
        }
        $ends = $this->chargeRefunds[$id] ?? PaymentOutcome::Succeeded->value;
        $decline = self::DECLINE_FOR[$ends] ?? null;
        $refund = $this->transaction('REFUND', $amount, match (true) {
            $decline !== null => 'FAILED',
            $ends === PaymentOutcome::Pending->value => 'PENDING',
            default => 'COMPLETED',
        }, $sourceId, $body, ['charge_id' => $id, 'method' => $charge['method'], 'failure_code' => $decline]);
        if ($decline !== null) {
            return self::refused(422, $decline, $refund['id']);
        }
        $this->change($id, ['amount_refunded' => $charge['amount_refunded'] + $amount]);
        if ($sourceId !== null) {
            $this->givenBack[$sourceId] = ($this->givenBack[$sourceId] ?? 0) + 1;
        }

        return self::json($refund);
    }

    /**
     * The answer to a saved card made from a one-time token, which it uses up.
     *
     * @param  array<array-key, mixed>  $body  The request's body.
     */
    private function saved(array $body): mixed
    {
        $token = is_string($body['token_id'] ?? null) ? $body['token_id'] : '';
        if (is_string($body['reference'] ?? null) && strlen($body['reference']) > self::CARD_REFERENCE_MAX_LENGTH) {
            return self::refused(422, 'invalid_data');
        }
        if (! isset($this->tokens[$token]) || $this->tokens[$token]['used']) {
            return self::refused(422, 'no_payment_method');
        }
        $this->tokens[$token]['used'] = true;
        if ($this->tokens[$token]['refusedAtSaving'] !== null) {
            return self::refused(422, $this->tokens[$token]['refusedAtSaving']);
        }
        $id = $this->newId('card');
        $this->cards[$id] = [
            'id' => $id,
            'type' => 'card',
            'reference' => is_string($body['reference'] ?? null) ? $body['reference'] : null,
            'name' => 'Sample Payer',
            'number' => '************4242',
            'fingerprint' => 'fp_'.$id,
            'card_type' => 'VISA',
            'exp_month' => 12,
            'exp_year' => (int) $this->clock->now()->format('Y') + 3,
            'created' => $this->now(),
            'modified' => $this->now(),
        ];
        $this->cardOutcomes[$id] = $this->tokens[$token]['outcome'];
        $this->cardRefunds[$id] = $this->tokens[$token]['refunds'];

        return self::json($this->cards[$id]);
    }

    /**
     * The answer to the list of saved cards, filtered by `reference`, a page at a time.
     *
     * @param  array<array-key, mixed>  $query  The request's query.
     */
    private function cardList(array $query): mixed
    {
        $cards = array_values(array_filter(
            array_diff_key($this->cards, $this->deleted),
            fn (array $card): bool => $this->cardFilterIgnored || ! isset($query['reference']) || $card['reference'] === $query['reference'],
        ));
        $page = max(1, (int) ($query['page'] ?? 1));
        $size = min(100, max(1, (int) ($query['page_size'] ?? 20)));

        return self::json(['page' => $page, 'page_size' => $size, 'total_entries' => count($cards), 'results' => array_slice($cards, ($page - 1) * $size, $size)]);
    }

    /**
     * The answer to a search of transactions: those created from `start_date` to `end_date`, both ends
     * included, in the order of `created`, a page at a time.
     *
     * @param  array<array-key, mixed>  $query  The request's query.
     */
    private function search(array $query): mixed
    {
        $from = is_string($query['start_date'] ?? null) ? $query['start_date'] : null;
        $until = is_string($query['end_date'] ?? null) ? $query['end_date'] : null;
        $found = array_values(array_filter(
            $this->transactions,
            fn (array $transaction): bool => $this->searchDatesIgnored || (($from === null || strcmp((string) $transaction['created'], $from) >= 0) && ($until === null || strcmp((string) $transaction['created'], $until) <= 0)),
        ));
        usort($found, static fn (array $one, array $other): int => strcmp((string) $one['created'], (string) $other['created']) ?: strcmp((string) $one['id'], (string) $other['id']));
        $page = max(1, (int) ($query['page'] ?? 1));
        $size = min(100, max(1, (int) ($query['page_size'] ?? 20)), $this->searchPageSizeServed ?? 100);

        return self::json(['page' => $page, 'page_size' => $size, 'total_entries' => count($found), 'results' => array_slice($found, ($page - 1) * $size, $size)]);
    }

    /**
     * The answer to deleting a saved card: the card, masked.
     *
     * @param  string  $id  The card's id.
     */
    private function cardDeleted(string $id): mixed
    {
        if (! isset($this->cards[$id]) || isset($this->deleted[$id])) {
            return self::refused(404, 'resource_not_found');
        }
        $this->deleted[$id] = true;

        return self::json($this->cards[$id]);
    }

    /**
     * Keep a new transaction.
     *
     * @param  string  $type  CHARGE or REFUND.
     * @param  int  $amount  Its amount, in cents.
     * @param  string  $status  Its status.
     * @param  ?string  $sourceId  Its `source_id`.
     * @param  array<array-key, mixed>  $body  The request it was made from.
     * @param  array<string, mixed>  $more  Its other fields.
     * @return array<string, mixed>
     */
    private function transaction(string $type, int $amount, string $status, ?string $sourceId, array $body, array $more): array
    {
        $id = $this->newId('txn');
        $this->transactions[$id] = [
            'id' => $id,
            'type' => $type,
            'account_id' => self::ACCOUNT_ID,
            'status' => $status,
            'amount' => $amount,
            'currency' => is_string($body['currency'] ?? null) ? $body['currency'] : 'USD',
            'reference' => is_string($body['reference'] ?? null) ? $body['reference'] : null,
            'data' => is_array($body['data'] ?? null) ? $body['data'] : null,
            'authorization_code' => $status === 'FAILED' ? null : 'AUTH'.$this->issued,
            'created' => $this->now(),
            'modified' => $this->now(),
            ...$more,
        ];
        if ($this->currencyAnswered === '') {
            unset($this->transactions[$id]['currency']);
        } elseif ($this->currencyAnswered !== null) {
            $this->transactions[$id]['currency'] = $this->currencyAnswered;
        }
        if ($sourceId !== null) {
            $this->bySource[$sourceId] = $id;
        }

        return $this->transactions[$id];
    }

    /**
     * A new id of the gateway's: its type as a letter prefix, sixteen random letters and the count issued,
     * so no id holds a run of digits long enough to be read as a card's number.
     *
     * @param  string  $type  What it is for.
     */
    private function newId(string $type): string
    {
        $this->issued++;

        return $type.'_'.strtr(bin2hex(random_bytes(8)), '0123456789', 'ghijklmnop').$this->issued;
    }

    /**
     * The time now, as the gateway writes a moment.
     */
    private function now(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }

    /**
     * A request whose answer never comes back: the connection drops.
     *
     * @param  Request  $request  The request.
     */
    private static function lost(Request $request): mixed
    {
        return Factory::failedConnection('Could not resolve host: api.8am.com')($request);
    }

    /**
     * An answer of JSON.
     *
     * @param  array<string, mixed>  $body  The body.
     */
    private static function json(array $body): mixed
    {
        return Factory::response((string) json_encode($body), 200, ['Content-Type' => 'application/json']);
    }

    /**
     * A refusal as the reference gives one.
     *
     * @param  int  $status  Its HTTP status.
     * @param  string  $code  Its message's code.
     * @param  ?string  $entityId  The record it is about, where there is one.
     */
    private static function refused(int $status, string $code, ?string $entityId = null): mixed
    {
        return Factory::response((string) json_encode(['messages' => [array_filter(['code' => $code, 'level' => 'error', 'message' => 'Refused: '.$code, 'facility' => 'gateway', 'entity_id' => $entityId])]]), $status, ['Content-Type' => 'application/json']);
    }
}
