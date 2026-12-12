<?php

declare(strict_types=1);

namespace Plugins\PayPal\Tests;

use Core\Exceptions\AuthValidationException;
use Core\Utils\CoreHelper;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Request as Psr7Request;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use PaypalServerSdkLib\Exceptions\ApiException;
use PaypalServerSdkLib\Http\ApiResponse;
use PaypalServerSdkLib\Http\HttpRequest;
use Plugins\PayPal\PayPalSettings;
use Plugins\PayPal\PayPalValues;
use Psr\Http\Message\ResponseInterface;

/**
 * PayPal's sandbox as its Orders v2, Payments v2, Vault v3, Customer Disputes v1, OAuth and legacy notification references
 * document it, from recorded shapes, with a payer who can approve a checkout on PayPal's pages and a
 * company that counts what it took. PayPal's library takes no HTTP client, so the REST API answers in
 * the library's place ({@see library()}): it is handed the name of the controller's method and its
 * options, the library's request models among them, and answers with the library's own answer, or its
 * exception where no answer came or no access token was given. Each call is also kept as the request the
 * library writes for it, its body the model as the library serializes it, so a test reads it as PayPal
 * would. The legacy confirmation address, the certificate host, the disputes and the transaction search,
 * which the library does not cover, are faked in Laravel's HTTP client (the search answering each record's payer where
 * it is asked for), which the plugin still calls them by. A capture, a refund
 * or a dispute a test says PayPal shows ({@see shows()}) is read as PayPal shows it, beside what its orders hold.
 *
 * Each client the library answers for gets an access token at its first call, as the library does, and
 * gets none while PayPal fails on its side or is out of reach, which the library raises alike; its own test asks for a token with the credentials it
 * names, which PayPal refuses unless they are the app's.
 *
 * A POST that carries `PayPal-Request-Id` is answered, when the same id comes again for the same call, with
 * what it answered the first time, and does nothing more, as PayPal documents; an answer of PayPal failing
 * on its side is not kept, so the same call sent again is made again. An order waits for the payer
 * (`PAYER_ACTION_REQUIRED`) until it is approved, and is then captured once: a second capture under
 * another id is `ORDER_ALREADY_CAPTURED`. A test chooses how an order's capture ends, how the refunds of
 * the next capture end, and whether a capture fails on PayPal's side before or after it took the money.
 * A refund is held to what is left of its capture after the refunds made of it before, and the capture
 * is marked refunded in part or in whole. A `custom_id` past PayPal's 127 characters is turned away, as
 * its references write. A setup token's approval page is on `www.sandbox.paypal.com`, named by the setup
 * token's own id, as the sandbox answers it.
 *
 * An order or a setup token made for PayPal's card fields carries a card as its payment source, and
 * waits until the payer types a card into the fields and submits them, which {@see approve()} stands for;
 * the vault then keeps a card, shown by its brand, last four digits and expiry. An order made with no
 * payment source, to charge a saved method, is `CREATED`, and is captured only with a vault id it holds
 * as its payment source and a stored credential the merchant started: a vault id it does not hold is
 * denied with `PERMISSION_DENIED`, as the sandbox answers it, and a test chooses how the
 * charges of the next method saved end ({@see nextMethodChargesEndWith()}). A test can also have PayPal answer the next call of a type as it says
 * ({@see respondNext()}), act on the next capture or refund and lose its answer on the way back
 * ({@see losesNextResponse()}), or change an order between the plugin's read of it and its capture
 * ({@see afterNextRead()}). The legacy confirmation address answers `VERIFIED` for a message it sent,
 * byte for byte, and `INVALID` for any other; the certificate host serves the one signing certificate it
 * was given. Nothing leaves the process.
 */
final class RecordedPayPal
{
    /** The app's client id. */
    public const string CLIENT_ID = 'AbCdEfGhIjKlMnOpQrStUvWxYz0123456789-sandbox_app';

    /** The app's secret. */
    public const string CLIENT_SECRET = 'EFghIJklMNopQRstUVwxYZ0123456789-secret_value';

    /** The access token it issues. */
    public const string ACCESS_TOKEN = 'A21AAExampleAccessTokenForTheSandboxApp0123456789';

    /** The id of the signing certificate it serves. */
    public const string CERTIFICATE_ID = 'CERT-360caa42-fca2a594-a5cafa77';

    /** The host PayPal's answers name in their own links, which is not the host the library calls. */
    public const string LINK_HOST = 'https://api.sandbox.paypal.com';

    /** The account's number, as the transaction search names it. */
    public const string ACCOUNT_NUMBER = 'C8XQK2MZ7ABCD';

    /** The id PayPal's vault gives the customer a method is saved for, of the sandbox's form. */
    public const string CUSTOMER_ID = 'rmJpVkTgHa';

    /** The longest `custom_id` PayPal takes, by its Orders v2 and Payments v2 references. */
    public const int CUSTOM_ID_MAX_LENGTH = 127;

    /** The HTTP client, faked. */
    public readonly Factory $http;

    /** Whether every request fails to connect. */
    public bool $unreachable = false;

    /** Whether every REST call is answered as PayPal failing on its side. */
    public bool $failing = false;

    /**
     * How the next capture fails on PayPal's side: `afterTaking`, with the money taken and the answer a
     * 500; `beforeTaking`, a 500 with nothing taken; `limited`, a 429 with nothing taken; null for none.
     */
    public ?string $captureFault = null;

    /** The signing certificate it serves, as PEM. */
    public ?string $certificate = null;

    /** @var list<array{method: string, path: string, status: int, body: string, type: string}> The answers given to the next calls that match, in order. */
    private array $nextAnswers = [];

    /** @var list<string> The calls, `capture` or `refund`, whose next one acts and whose answer is lost. */
    private array $losing = [];

    /** @var array<string, string> What becomes of an order once it is next read, by its id. */
    private array $afterRead = [];

    /** @var array<string, true> The orders PayPal fails on its side to show, by id. */
    private array $unreadable = [];

    /** @var array<string, array<string, mixed>> The orders, by id. */
    private array $orders = [];

    /** @var array<string, array<string, mixed>> The setup tokens, by id. */
    private array $setups = [];

    /** @var array<string, array{type: string, from: string}> The saved methods in the vault, by token: `paypal` or `card`, and the setup token or the order it came from. */
    private array $vault = [];

    /** @var array<string, true> The saved methods deleted, by token. */
    private array $deletedMethods = [];

    /** @var array<string, array{status: string, issue?: string, code?: string, advice?: string}> How the charges of each saved method end, by its token. */
    private array $methodEndings = [];

    /** @var ?array{status: string, issue?: string, code?: string, advice?: string} How the charges of the next method saved are to end. */
    private ?array $nextMethodEnding = null;

    /** @var array<string, array{status: string, issue?: string, code?: string, advice?: string}> How each order's capture is to end, by its id. */
    private array $endings = [];

    /** @var array<string, PromiseInterface> What each request id was answered, by call and id. */
    private array $answered = [];

    /** @var array<string, int> How many times money was taken, by the system's reference. */
    private array $taken = [];

    /** @var array<string, int> How many times money was given back, or began to be, by the refund's reference. */
    private array $givenBack = [];

    /** @var array{status: string, issue?: string, code?: string, advice?: string} How the refunds of the next capture are to end. */
    private array $nextRefunds = ['status' => 'COMPLETED'];

    /** @var array<string, array<string, array<string, mixed>>> The captures, refunds and disputes a test says PayPal shows, by type and id. */
    private array $shown = [];

    /** @var list<array<string, mixed>> The account's transactions the search shows, each as its `transaction_info`. */
    private array $transactions = [];

    /** @var ?array{status: int, body: string, type: string} What the next search is answered, whatever it asks; null for the search's own answer. */
    private ?array $nextSearchAnswer = null;

    /** @var array<string, array<string, mixed>> The payer of each transaction that names one, as the search's `payer_info`, by the transaction's id. */
    private array $payers = [];

    /** @var ?array{status: int, name: string, issue: string} How PayPal refuses the next searches; null while it answers them. */
    private ?array $searchRefusal = null;

    /** How many records a page of the search holds, whatever is asked; null for the size asked. */
    private ?int $searchPageSize = null;

    /** Whether each page of the search after the first begins again with the last record of the page before. */
    private bool $searchRepeats = false;

    /** How many searches from now on are answered 401, as for a token run out. */
    private int $searchTokenRunsOut = 0;

    /** @var list<string> The legacy notifications it sent, byte for byte. */
    private array $sent = [];

    /** How the next legacy confirmation fails: `unreachable`, `unavailable`, or null for none. */
    private ?string $confirmationFault = null;

    /** How many ids it has made. */
    private int $made = 0;

    /** @var list<Request> Every request made, in order: the library's as it writes them, and Laravel's client's. */
    private array $sentRequests = [];

    /** @var list<array{method: string, options: array<string, mixed>}> Every call handed to the library, in order. */
    private array $handed = [];

    /**
     * Fake the client.
     */
    public function __construct()
    {
        $this->http = new Factory;
        $this->http->fake(function (Request $request): PromiseInterface {
            $this->sentRequests[] = $request;

            return $this->respond($request);
        });
    }

    /**
     * The library's controllers, for one client of the library: given the name of a controller's method and
     * its options, it answers as that method does. The client gets an access token at its first call that
     * needs one, and keeps it.
     *
     * @return \Closure(string, array<string, mixed>): ApiResponse
     */
    public function library(): \Closure
    {
        $client = new \ArrayObject(['token' => false]);

        return function (string $method, array $options) use ($client): ApiResponse {
            if ($method !== 'requestToken' && $client['token'] !== true) {
                $basic = 'Basic '.base64_encode(self::CLIENT_ID.':'.self::CLIENT_SECRET);
                try {
                    $token = $this->call('requestToken', ['authorization' => $basic], false);
                } catch (ApiException) {
                    // The library takes a token it could not fetch for none, whatever the reason.
                    $token = null;
                }
                if ($token?->getStatusCode() !== 200) {
                    // The library's own words when no access token was given.
                    throw AuthValidationException::init(['Client is not authorized. An OAuth token is needed to make API calls.']);
                }
                $client['token'] = true;
            }

            return $this->call($method, $options, true);
        };
    }

    /**
     * Every call handed to the library, in order: the name of the controller's method and its options.
     *
     * @return list<array{method: string, options: array<string, mixed>}>
     */
    public function handed(): array
    {
        return $this->handed;
    }

    /**
     * The payer approves an order or a setup token on PayPal's pages.
     *
     * @param  string  $id  Its id.
     */
    public function approve(string $id): void
    {
        if (isset($this->orders[$id])) {
            $this->orders[$id]['status'] = 'APPROVED';
        }
        if (isset($this->setups[$id])) {
            // The sandbox keeps a card setup token that asks for the bank's check and names no way back for it CREATED.
            $this->setups[$id]['status'] = ($this->setups[$id]['unapprovable'] ?? false) ? 'CREATED' : 'APPROVED';
        }
    }

    /**
     * Whether an id is a setup token's, as against an order's.
     *
     * @param  string  $id  The id.
     */
    public function isSetup(string $id): bool
    {
        return isset($this->setups[$id]);
    }

    /**
     * PayPal lets an order it was never told to capture run out, and has it no more.
     *
     * @param  string  $id  The order.
     */
    public function letRunOut(string $id): void
    {
        unset($this->orders[$id]);
    }

    /**
     * PayPal voids an order the payer never approved: it stays readable, `VOIDED`.
     *
     * @param  string  $id  The order.
     */
    public function void(string $id): void
    {
        if (isset($this->orders[$id])) {
            $this->orders[$id]['status'] = 'VOIDED';
        }
    }

    /**
     * PayPal answers the next REST call of a method whose path matches a pattern with this answer, and
     * does nothing for it.
     *
     * @param  string  $method  The method.
     * @param  string  $path  A regular expression the path matches.
     * @param  int  $status  The status.
     * @param  string  $body  The body.
     * @param  string  $type  Its content type.
     */
    public function respondNext(string $method, string $path, int $status, string $body, string $type = 'application/json'): void
    {
        $this->nextAnswers[] = ['method' => $method, 'path' => $path, 'status' => $status, 'body' => $body, 'type' => $type];
    }

    /**
     * PayPal acts on the next call of a type, keeps its answer under the call's request id as it does for
     * any answer, and the answer is lost on the way back: the plugin sees no answer in time.
     *
     * @param  string  $call  `capture` or `refund`.
     */
    public function losesNextResponse(string $call): void
    {
        $this->losing[] = $call;
    }

    /**
     * Once the plugin next reads an order, PayPal changes it before the capture comes: `captured`, by a
     * capture made under another request; `capturedThenUnreadable`, the same, and PayPal then fails on its
     * side to show the order; or `runOut`, PayPal has the order no more.
     *
     * @param  string  $id  The order.
     * @param  string  $then  What becomes of it.
     */
    public function afterNextRead(string $id, string $then): void
    {
        $this->afterRead[$id] = $then;
    }

    /**
     * PayPal captures an approved order now, by a capture made under another request, such as a
     * completion that was already on its way when a new checkout was begun.
     *
     * @param  string  $id  The order.
     */
    public function captureNow(string $id): void
    {
        if (isset($this->orders[$id]) && $this->orders[$id]['captures'] === []) {
            $this->takeCapture($id, $this->endings[$id] ?? ['status' => 'COMPLETED']);
        }
    }

    /**
     * How many saved accounts the vault holds now.
     */
    public function methodsHeld(): int
    {
        return count($this->vault);
    }

    /**
     * The confirmation address fails the next legacy notification sent back to it: out of reach when
     * true, an answer of status 503 when false.
     *
     * @param  bool  $unreachable  Whether it cannot be reached.
     */
    public function failNextConfirmation(bool $unreachable): void
    {
        $this->confirmationFault = $unreachable ? 'unreachable' : 'unavailable';
    }

    /**
     * Say how an order's capture ends: a capture status, with the bank's response code where it is
     * given, or an issue PayPal turns it down with.
     *
     * @param  string  $orderId  The order.
     * @param  string  $status  COMPLETED, PENDING, DECLINED or FAILED; ignored when an issue is given.
     * @param  ?string  $issue  The issue of a 422 answer.
     * @param  ?string  $code  The bank's response code PayPal gives with the capture, such as 5120.
     * @param  ?string  $advice  The card network's payment advice code PayPal gives with it, such as 21.
     */
    public function endWith(string $orderId, string $status, ?string $issue = null, ?string $code = null, ?string $advice = null): void
    {
        $this->endings[$orderId] = self::ending($status, $issue, $code, $advice);
    }

    /**
     * Say how the charges made with the payer away to the next method the vault keeps end: a capture
     * status, or an issue PayPal turns them down with.
     *
     * @param  string  $status  COMPLETED, PENDING, DECLINED or FAILED; ignored when an issue is given.
     * @param  ?string  $issue  The issue of a 422 answer.
     * @param  ?string  $code  The bank's response code PayPal gives with the capture.
     */
    public function nextMethodChargesEndWith(string $status, ?string $issue = null, ?string $code = null): void
    {
        $this->nextMethodEnding = self::ending($status, $issue, $code, null);
    }

    /**
     * How a capture ends, as a test says it.
     *
     * @param  string  $status  The capture's status.
     * @param  ?string  $issue  The issue of a 422 answer.
     * @param  ?string  $code  The bank's response code.
     * @param  ?string  $advice  The payment advice code.
     * @return array{status: string, issue?: string, code?: string, advice?: string}
     */
    private static function ending(string $status, ?string $issue, ?string $code, ?string $advice): array
    {
        return array_filter(['status' => $status, 'issue' => $issue, 'code' => $code, 'advice' => $advice], static fn (?string $value): bool => $value !== null);
    }

    /**
     * The type of the method a token of the vault keeps, `paypal` or `card`; null for one it does not keep.
     *
     * @param  string  $token  The token.
     */
    public function methodTypeOf(string $token): ?string
    {
        return $this->vault[$token]['type'] ?? null;
    }

    /**
     * Say how the refunds of the next capture end: a refund status, or an issue PayPal turns them down with.
     *
     * @param  string  $status  COMPLETED, PENDING or FAILED; ignored when an issue is given.
     * @param  ?string  $issue  The issue of a 422 answer.
     */
    public function refundsEndWith(string $status, ?string $issue = null): void
    {
        $this->nextRefunds = $issue === null ? ['status' => $status] : ['status' => $status, 'issue' => $issue];
    }

    /**
     * PayPal shows a capture, a refund or a dispute, as its read answers it, beside those its orders hold.
     *
     * @param  string  $type  `capture`, `refund` or `dispute`.
     * @param  array<string, mixed>  $resource  The resource, as PayPal writes it, with its id (`dispute_id` for a dispute).
     */
    public function shows(string $type, array $resource): void
    {
        $id = $resource[$type === 'dispute' ? 'dispute_id' : 'id'] ?? null;
        if (! is_string($id)) {
            throw new \LogicException('A resource PayPal shows has its id.');
        }
        $this->shown[$type][$id] = $resource;
    }

    /**
     * A transaction of the account, as the transaction search shows it: an id of PayPal's form, its event
     * code, its time, its amount with its sign, and its fee as PayPal's sample writes one, below nothing
     * where PayPal kept it.
     *
     * @param  string  $code  Its event code, such as `T0006` for a payment received.
     * @param  \DateTimeImmutable  $at  When it was made.
     * @param  string  $value  Its amount, such as "45.00", or "-45.00" for money that left the balance.
     * @param  ?string  $fee  Its fee, such as "-1.61"; null for none.
     * @param  string  $currency  Its currency.
     * @param  string  $status  Its status: `S` for completed, as PayPal's search writes it.
     * @param  ?string  $id  The id of a record it gives again, changed; null for a new one.
     * @return string Its id.
     */
    public function transacts(string $code, \DateTimeImmutable $at, string $value, ?string $fee = null, string $currency = 'USD', string $status = 'S', ?string $id = null): string
    {
        $id ??= $this->id();
        $time = $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\\TH:i:sO');
        $this->transactions[] = array_filter([
            'paypal_account_id' => 'LPLWNMTBWMFAY',
            'transaction_id' => $id,
            'transaction_event_code' => $code,
            'transaction_initiation_date' => $time,
            'transaction_updated_date' => $time,
            'transaction_amount' => ['currency_code' => $currency, 'value' => $value],
            'fee_amount' => $fee === null ? null : ['currency_code' => $currency, 'value' => $fee],
            'transaction_status' => $status,
            'transaction_subject' => 'Sample transaction',
            'ending_balance' => ['currency_code' => $currency, 'value' => '0.00'],
            'available_balance' => ['currency_code' => $currency, 'value' => '0.00'],
            'protection_eligibility' => '01',
        ], static fn (mixed $field): bool => $field !== null);

        return $id;
    }

    /**
     * A transaction the search shows with a reference beside its details, as PayPal's search writes one
     * (`paypal_reference_id` and `paypal_reference_id_type`), and its payer where one is given: a
     * subscription's payment, by default, of a subscription PayPal runs itself.
     *
     * @param  string  $reference  The reference, such as a subscription's `I-` id.
     * @param  \DateTimeImmutable  $at  When it was made.
     * @param  string  $value  Its amount, such as "25.00".
     * @param  ?string  $payerEmail  The payer's email address; null for a payer the search names by no address.
     * @param  string  $code  Its event code: `T0002` for a subscription's payment.
     * @param  string  $status  Its status: `S` for completed.
     * @param  string  $referenceType  What the reference is: `SUB` for a subscription, `TXN`, `ODR` or `PAP` otherwise.
     * @return string Its id.
     */
    public function transactsFor(string $reference, \DateTimeImmutable $at, string $value, ?string $payerEmail, string $code = 'T0002', string $status = 'S', string $referenceType = 'SUB'): string
    {
        $id = $this->transacts($code, $at, $value, str_starts_with($value, '-') ? null : '-1.03', 'USD', $status);
        $last = count($this->transactions) - 1;
        $this->transactions[$last]['paypal_reference_id'] = $reference;
        $this->transactions[$last]['paypal_reference_id_type'] = $referenceType;
        $this->payers[$id] = array_filter([
            'account_id' => 'QWERTY12ASDFG',
            'email_address' => $payerEmail,
            'address_status' => 'Y',
            'payer_status' => 'Y',
            'payer_name' => ['alternate_full_name' => 'Sample Payer'],
            'country_code' => 'US',
        ], static fn (mixed $field): bool => $field !== null);

        return $id;
    }

    /**
     * PayPal answers the next search with this answer, whatever it asks, as when something between
     * answers in its place.
     *
     * @param  int  $status  The status.
     * @param  string  $body  The body.
     * @param  string  $type  Its content type.
     */
    public function respondsNextSearch(int $status, string $body, string $type): void
    {
        $this->nextSearchAnswer = ['status' => $status, 'body' => $body, 'type' => $type];
    }

    /**
     * PayPal refuses every search from now on: with 403, as it answers a REST app without Transaction
     * search, or with another status, as when it fails on its side.
     *
     * @param  int  $status  The status.
     */
    public function refusesSearch(int $status = 403): void
    {
        $this->searchRefusal = $status === 403
            ? ['status' => 403, 'name' => 'NOT_AUTHORIZED', 'issue' => 'PERMISSION_DENIED']
            : ['status' => $status, 'name' => 'INTERNAL_SERVER_ERROR', 'issue' => 'INTERNAL_SERVER_ERROR'];
    }

    /**
     * PayPal answers searches again, as once an admin turned Transaction search on.
     */
    public function allowsSearch(): void
    {
        $this->searchRefusal = null;
    }

    /**
     * The search answers pages of a size of its own, and may give the last record of a page again at the
     * start of the next, as when a record comes in between two pages read.
     *
     * @param  int  $size  How many records a page holds.
     * @param  bool  $repeats  Whether each page after the first begins with the last record of the page before.
     */
    public function searchesInPagesOf(int $size, bool $repeats = false): void
    {
        $this->searchPageSize = $size;
        $this->searchRepeats = $repeats;
    }

    /**
     * The next searches are answered 401, as PayPal answers a token that has run out, whatever token they carry.
     *
     * @param  int  $times  How many.
     */
    public function searchTokenRunsOut(int $times = 1): void
    {
        $this->searchTokenRunsOut = $times;
    }

    /**
     * How many access tokens were asked for.
     */
    public function tokensAsked(): int
    {
        return count($this->requestsTo('POST', PayPalSettings::API[PayPalSettings::SANDBOX].'/v1/oauth2/token'));
    }

    /**
     * Send a legacy notification, as PayPal does: it is then confirmed when it comes back exactly.
     *
     * @param  string  $body  Its body.
     */
    public function sends(string $body): void
    {
        $this->sent[] = $body;
    }

    /**
     * How many times money was taken under a reference.
     *
     * @param  string  $reference  The system's own id.
     */
    public function timesTaken(string $reference): int
    {
        return $this->taken[$reference] ?? 0;
    }

    /**
     * How many times money was given back, or began to be, under a refund's reference.
     *
     * @param  string  $reference  The system's own id for the refund.
     */
    public function timesGivenBack(string $reference): int
    {
        return $this->givenBack[$reference] ?? 0;
    }

    /**
     * Every order it has, by id.
     *
     * @return array<string, array<string, mixed>>
     */
    public function orders(): array
    {
        return $this->orders;
    }

    /**
     * Every request made, in order.
     *
     * @return list<Request>
     */
    public function requests(): array
    {
        return $this->sentRequests;
    }

    /**
     * The requests to an address that begins so, in order.
     *
     * @param  string  $method  The method.
     * @param  string  $start  The start of the address.
     * @return list<Request>
     */
    public function requestsTo(string $method, string $start): array
    {
        return array_values(array_filter($this->requests(), static fn (Request $request): bool => $request->method() === $method && str_starts_with($request->url(), $start)));
    }

    /**
     * The answer of the legacy confirmation address or the certificate host, as the documentation gives it.
     *
     * @param  Request  $request  The request.
     */
    private function respond(Request $request): PromiseInterface
    {
        if ($this->unreachable) {
            return Factory::failedConnection('Could not resolve host: api-m.sandbox.paypal.com')($request);
        }
        $url = $request->url();
        if (in_array($url, PayPalSettings::LEGACY_CONFIRMATION, true) && $this->confirmationFault !== null) {
            $fault = $this->confirmationFault;
            $this->confirmationFault = null;

            return $fault === 'unreachable'
                ? Factory::failedConnection('Could not resolve host: ipnpb.sandbox.paypal.com')($request)
                : Factory::response('Service Unavailable', 503, ['Content-Type' => 'text/html; charset=UTF-8']);
        }
        $search = PayPalSettings::API[PayPalSettings::SANDBOX].'/v1/reporting/transactions';
        if ($url === $search || str_starts_with($url, $search.'?')) {
            return $this->searched($request);
        }
        $disputes = PayPalSettings::API[PayPalSettings::SANDBOX].'/v1/customer/disputes/';
        if (str_starts_with($url, $disputes)) {
            return $this->disputeRead($request, rawurldecode(substr($url, strlen($disputes))));
        }
        if ($url === PayPalSettings::LEGACY_CONFIRMATION[PayPalSettings::SANDBOX]) {
            return $this->confirmed($request);
        }
        if ($url === 'https://'.PayPalSettings::CERTIFICATE_HOST[PayPalSettings::SANDBOX].'/v1/notifications/certs/'.self::CERTIFICATE_ID && $this->certificate !== null) {
            return Factory::response($this->certificate, 200, ['Content-Type' => 'application/x-x509-ca-cert']);
        }

        return Factory::response('', 404);
    }

    /**
     * One call of the library's: kept as the request the library writes for it, and answered as the
     * documentation gives it, or with the library's exception when no answer comes.
     *
     * @param  string  $method  The controller's method.
     * @param  array<string, mixed>  $options  Its options.
     * @param  bool  $handed  Whether the plugin handed it, as against the library's own call for a token.
     *
     * @throws ApiException When PayPal cannot be reached, or the answer is lost on the way back.
     */
    private function call(string $method, array $options, bool $handed): ApiResponse
    {
        if ($handed) {
            $this->handed[] = ['method' => $method, 'options' => $options];
        }
        $request = self::written($method, $options);
        $this->sentRequests[] = $request;
        $sent = new HttpRequest($request->method(), [], $request->url());
        if ($this->unreachable) {
            throw new ApiException('Could not resolve host: api-m.sandbox.paypal.com', $sent, null);
        }
        $path = substr($request->url(), strlen(PayPalSettings::API[PayPalSettings::SANDBOX]));
        $answer = $this->restResponse($request, $path);
        if ($answer === null) {
            throw new ApiException('Operation timed out after 10000 milliseconds with 0 bytes received', $sent, null);
        }
        $response = $answer->wait();
        if (! $response instanceof ResponseInterface) {
            throw new \LogicException('A recorded answer is a response.');
        }
        $headers = array_map(static fn (array $values): string => implode(', ', $values), $response->getHeaders());

        return new ApiResponse($sent, $response->getStatusCode(), null, $headers, null, (string) $response->getBody());
    }

    /**
     * The request the library writes for a call: its method, PayPal's address for it, the request id and
     * the credentials it carries in its headers, and its body, the model as the library serializes it.
     *
     * @param  string  $method  The controller's method.
     * @param  array<string, mixed>  $options  Its options.
     */
    private static function written(string $method, array $options): Request
    {
        $id = static fn (string $key): string => rawurlencode(is_string($options[$key] ?? null) ? $options[$key] : '');
        [$verb, $path] = match ($method) {
            'requestToken' => ['POST', '/v1/oauth2/token'],
            'createOrder' => ['POST', '/v2/checkout/orders'],
            'getOrder' => ['GET', '/v2/checkout/orders/'.$id('id')],
            'captureOrder' => ['POST', '/v2/checkout/orders/'.$id('id').'/capture'],
            'refundCapturedPayment' => ['POST', '/v2/payments/captures/'.$id('captureId').'/refund'],
            'getCapturedPayment' => ['GET', '/v2/payments/captures/'.$id('captureId')],
            'getRefund' => ['GET', '/v2/payments/refunds/'.$id('refundId')],
            'createSetupToken' => ['POST', '/v3/vault/setup-tokens'],
            'getSetupToken' => ['GET', '/v3/vault/setup-tokens/'.$id('id')],
            'createPaymentToken' => ['POST', '/v3/vault/payment-tokens'],
            'getPaymentToken' => ['GET', '/v3/vault/payment-tokens/'.$id('id')],
            'deletePaymentToken' => ['DELETE', '/v3/vault/payment-tokens/'.$id('id')],
            default => throw new \LogicException("The library has no method {$method} the plugin calls."),
        };
        $body = $method === 'requestToken' ? 'grant_type=client_credentials' : (string) CoreHelper::serialize($options['body'] ?? null);
        $headers = array_filter([
            'Authorization' => is_string($options['authorization'] ?? null) ? $options['authorization'] : null,
            'Content-Type' => $method === 'requestToken' ? 'application/x-www-form-urlencoded' : ($body === '' ? null : 'application/json'),
            'PayPal-Request-Id' => is_string($options['paypalRequestId'] ?? null) ? $options['paypalRequestId'] : null,
        ], static fn (?string $value): bool => $value !== null);

        return new Request(new Psr7Request($verb, PayPalSettings::API[PayPalSettings::SANDBOX].$path, $headers, $body));
    }

    /**
     * The answer of one REST call, as the documentation gives it; null when PayPal acts and its answer is
     * lost on the way back.
     *
     * @param  Request  $request  The request, as the library writes it.
     * @param  string  $path  Its path.
     */
    private function restResponse(Request $request, string $path): ?PromiseInterface
    {
        if ($this->failing) {
            return self::json(['name' => 'INTERNAL_SERVER_ERROR', 'message' => 'An internal server error occurred.', 'debug_id' => '90957fca61718'], 500);
        }
        if ($path === '/v1/oauth2/token') {
            return $request->hasHeader('Authorization', 'Basic '.base64_encode(self::CLIENT_ID.':'.self::CLIENT_SECRET))
                ? self::json(['scope' => 'https://uri.paypal.com/services/payments/payment', 'access_token' => self::ACCESS_TOKEN, 'token_type' => 'Bearer', 'app_id' => 'APP-80W284485P519543T', 'expires_in' => 32400, 'nonce' => 'Zabc0123456789nonce'])
                : self::json(['error' => 'invalid_client', 'error_description' => 'Client Authentication failed'], 401);
        }
        foreach ($this->nextAnswers as $index => $next) {
            if ($next['method'] === $request->method() && preg_match($next['path'], $path) === 1) {
                array_splice($this->nextAnswers, $index, 1);

                return Factory::response($next['body'], $next['status'], ['Content-Type' => $next['type']]);
            }
        }
        $requestId = $request->header('PayPal-Request-Id')[0] ?? null;
        $call = $request->method().' '.(string) preg_replace('/[A-Z0-9]{17}/', '{id}', $path);
        if ($request->method() === 'POST' && $requestId !== null && array_key_exists($call.' '.$requestId, $this->answered)) {
            return $this->answered[$call.' '.$requestId];
        }
        $answer = $this->rest($request, $path);
        if ($request->method() === 'POST' && $requestId !== null && ! self::failedOnItsSide($answer)) {
            $this->answered[$call.' '.$requestId] = $answer;
        }
        $type = match (true) {
            str_ends_with($path, '/capture') => 'capture',
            str_ends_with($path, '/refund') => 'refund',
            default => null,
        };
        $lost = $type === null ? false : array_search($type, $this->losing, true);
        if ($request->method() === 'POST' && $lost !== false) {
            array_splice($this->losing, $lost, 1);

            return null;
        }

        return $answer;
    }

    /**
     * The answer of one REST call.
     *
     * @param  Request  $request  The request.
     * @param  string  $path  Its path.
     */
    private function rest(Request $request, string $path): PromiseInterface
    {
        $method = $request->method();
        $data = $request->data();

        return match (true) {
            $method === 'POST' && $path === '/v2/checkout/orders' => $this->createdOrder($data),
            $method === 'GET' && preg_match('#^/v2/checkout/orders/([A-Z0-9]+)$#', $path, $id) === 1 => $this->read($id[1]),
            $method === 'POST' && preg_match('#^/v2/checkout/orders/([A-Z0-9]+)/capture$#', $path, $id) === 1 => $this->captured($id[1], $request),
            $method === 'POST' && preg_match('#^/v2/payments/captures/([A-Z0-9]+)/refund$#', $path, $id) === 1 => $this->refunded($id[1], $data),
            $method === 'GET' && preg_match('#^/v2/payments/(captures|refunds)/([A-Z0-9]+)$#', $path, $id) === 1 => $this->payment($id[1] === 'captures' ? 'capture' : 'refund', $id[2]),
            $method === 'POST' && $path === '/v3/vault/setup-tokens' => $this->createdSetup($data),
            $method === 'GET' && preg_match('#^/v3/vault/setup-tokens/([A-Z0-9]+)$#', $path, $id) === 1 => isset($this->setups[$id[1]]) ? self::json(array_diff_key($this->setups[$id[1]], ['unapprovable' => true])) : self::notFound(),
            $method === 'GET' && preg_match('#^/v3/vault/payment-tokens/([A-Za-z0-9_-]+)$#', $path, $id) === 1 => isset($this->vault[$id[1]]) ? self::json($this->paymentToken($id[1])) : self::notFound(),
            $method === 'POST' && $path === '/v3/vault/payment-tokens' => $this->vaulted($data),
            $method === 'DELETE' && preg_match('#^/v3/vault/payment-tokens/([A-Za-z0-9_-]+)$#', $path, $id) === 1 => $this->deleted($id[1]),
            default => self::notFound(),
        };
    }

    /**
     * An order as a read shows it, and what then becomes of it as a test said.
     *
     * @param  string  $id  The order.
     */
    private function read(string $id): PromiseInterface
    {
        if (isset($this->unreadable[$id])) {
            return self::json(['name' => 'INTERNAL_SERVER_ERROR', 'message' => 'An internal server error occurred.', 'debug_id' => '90957fca61722'], 500);
        }
        if (! isset($this->orders[$id])) {
            return self::notFound();
        }
        $answer = self::json($this->order($id));
        $then = $this->afterRead[$id] ?? null;
        unset($this->afterRead[$id]);
        if ($then === 'runOut') {
            $this->letRunOut($id);
        }
        if ($then === 'captured' || $then === 'capturedThenUnreadable') {
            $this->takeCapture($id, $this->endings[$id] ?? ['status' => 'COMPLETED']);
            if ($then === 'capturedThenUnreadable') {
                $this->unreadable[$id] = true;
            }
        }

        return $answer;
    }

    /**
     * A new order.
     *
     * @param  array<array-key, mixed>  $data  The body.
     */
    private function createdOrder(array $data): PromiseInterface
    {
        $unit = $data['purchase_units'][0] ?? null;
        $source = match (true) {
            ! isset($data['payment_source']) => 'none',
            isset($data['payment_source']['card']) => 'card',
            default => 'paypal',
        };
        $context = $data['payment_source']['paypal']['experience_context'] ?? null;
        if (($data['intent'] ?? null) !== 'CAPTURE' || ! is_array($unit) || ! is_array($unit['amount'] ?? null)
            || ($source === 'card' && isset($data['payment_source']['card']['number']))) {
            return self::issue(400, 'INVALID_REQUEST', 'MISSING_REQUIRED_PARAMETER');
        }
        if ($source === 'paypal' && isset($data['payment_source']['paypal']['attributes']['vault']) && ! isset($context['return_url'], $context['cancel_url'])) {
            // The sandbox makes an order that saves a PayPal account only with both ways back.
            return self::issue(422, 'UNPROCESSABLE_ENTITY', 'RETURN_URL_REQUIRED');
        }
        if (strlen(is_string($unit['custom_id'] ?? null) ? $unit['custom_id'] : '') > self::CUSTOM_ID_MAX_LENGTH) {
            return self::issue(400, 'INVALID_REQUEST', 'INVALID_STRING_MAX_LENGTH');
        }
        $id = $this->id();
        $status = $source === 'paypal' ? 'PAYER_ACTION_REQUIRED' : 'CREATED';
        $this->orders[$id] = [
            'id' => $id,
            'status' => $status,
            'unit' => $unit,
            'source' => $source,
            'vault' => isset($data['payment_source'][$source]['attributes']['vault']),
            'context' => $context,
            'captures' => [],
            'refunds' => [],
        ];
        $links = [['href' => PayPalSettings::API[PayPalSettings::SANDBOX].'/v2/checkout/orders/'.$id, 'rel' => 'self', 'method' => 'GET']];
        if ($source === 'paypal') {
            $links[] = ['href' => 'https://www.sandbox.paypal.com/checkoutnow?token='.$id, 'rel' => 'payer-action', 'method' => 'GET'];
        }

        return self::json(array_filter(['id' => $id, 'status' => $status, 'payment_source' => $source === 'none' ? null : [$source => (object) []], 'links' => $links], static fn (mixed $value): bool => $value !== null), 200);
    }

    /**
     * The capture of an order.
     *
     * @param  string  $id  The order.
     * @param  Request  $request  The request.
     */
    private function captured(string $id, Request $request): PromiseInterface
    {
        if (! isset($this->orders[$id])) {
            return self::notFound();
        }
        $order = $this->orders[$id];
        $saved = $order['source'] === 'none' ? $this->savedSource($request) : null;
        if (($order['source'] === 'none') !== ($saved !== null) || ($saved === null && $request->body() !== '{}')) {
            return self::issue(400, 'INVALID_REQUEST', 'MALFORMED_REQUEST_JSON');
        }
        if ($order['captures'] !== []) {
            return self::issue(422, 'UNPROCESSABLE_ENTITY', 'ORDER_ALREADY_CAPTURED');
        }
        if ($saved !== null && ($saved['issue'] ?? null) === 'PERMISSION_DENIED') {
            // The sandbox answers a vault id it does not hold for the account so, and not with INVALID_VAULT_ID.
            return self::denied();
        }
        if ($saved !== null && ($saved['issue'] ?? null) !== null) {
            return self::issue(422, 'UNPROCESSABLE_ENTITY', (string) $saved['issue']);
        }
        if ($saved === null && $order['status'] !== 'APPROVED') {
            return self::issue(422, 'UNPROCESSABLE_ENTITY', 'ORDER_NOT_APPROVED');
        }
        $fault = $this->captureFault;
        $this->captureFault = null;
        if ($fault === 'beforeTaking') {
            return self::json(['name' => 'INTERNAL_SERVER_ERROR', 'message' => 'An internal server error occurred.', 'debug_id' => '90957fca61719'], 500);
        }
        if ($fault === 'limited') {
            return self::json(['name' => 'RATE_LIMIT_REACHED', 'message' => 'Too many requests. Blocked due to rate limiting.', 'debug_id' => '90957fca61720'], 429);
        }
        $ending = $saved === null ? $this->endings[$id] ?? ['status' => 'COMPLETED'] : $this->methodEndings[(string) $saved['token']] ?? ['status' => 'COMPLETED'];
        if (isset($ending['issue'])) {
            return self::issue(422, 'UNPROCESSABLE_ENTITY', $ending['issue']);
        }
        if ($saved !== null) {
            $this->orders[$id]['source'] = (string) $saved['type'];
            $this->orders[$id]['charged'] = (string) $saved['token'];
        }
        $this->takeCapture($id, $ending);

        return $fault === 'afterTaking'
            ? self::json(['name' => 'INTERNAL_SERVER_ERROR', 'message' => 'An internal server error occurred.', 'debug_id' => '90957fca61721'], 500)
            : self::json($this->order($id), 201);
    }

    /**
     * The saved method a capture of an order made with no payment source names, as PayPal takes it: one
     * vault id of the type its payment source names, and a stored credential the merchant started; the
     * issue PayPal turns it down with where the vault does not hold that id of that type. Null when the
     * capture names no such source.
     *
     * @param  Request  $request  The capture.
     * @return ?array{type: string, token: string, issue: ?string}
     */
    private function savedSource(Request $request): ?array
    {
        $source = $request->data()['payment_source'] ?? null;
        if (! is_array($source) || count($source) !== 1) {
            return null;
        }
        $type = (string) array_key_first($source);
        $token = $source[$type]['vault_id'] ?? null;
        if (! in_array($type, ['card', 'paypal'], true) || ! is_string($token) || ($source[$type]['stored_credential']['payment_initiator'] ?? null) !== 'MERCHANT') {
            return null;
        }
        $issue = match (true) {
            ! isset($this->vault[$token]) => 'PERMISSION_DENIED',
            $this->vault[$token]['type'] !== $type => 'MISMATCHED_VAULT_ID_TO_PAYMENT_SOURCE',
            default => null,
        };

        return ['type' => $type, 'token' => $token, 'issue' => $issue];
    }

    /**
     * PayPal captures an order, ending as a test said.
     *
     * @param  string  $id  The order.
     * @param  array{status: string, issue?: string, code?: string, advice?: string}  $ending  How the capture ends.
     */
    private function takeCapture(string $id, array $ending): void
    {
        $order = $this->orders[$id];
        $reference = (string) str_replace(',', ':', (string) $order['unit']['custom_id']);
        if (in_array($ending['status'], ['COMPLETED', 'PENDING'], true)) {
            $this->taken[$reference] = ($this->taken[$reference] ?? 0) + 1;
        }
        $this->orders[$id]['status'] = 'COMPLETED';
        $this->orders[$id]['captures'][] = array_filter([
            'id' => $this->id(),
            'status' => $ending['status'],
            'status_details' => $ending['status'] === 'PENDING' ? ['reason' => 'ECHECK'] : null,
            'processor_response' => isset($ending['code']) ? array_filter(['response_code' => $ending['code'], 'payment_advice_code' => $ending['advice'] ?? null]) : null,
            'amount' => $order['unit']['amount'],
            'final_capture' => true,
            'custom_id' => $order['unit']['custom_id'],
            'create_time' => '2027-01-15T08:00:00Z',
            'update_time' => '2027-01-15T08:00:01Z',
            'refunds_end' => $this->nextRefunds,
        ], static fn (mixed $value): bool => $value !== null);
        $this->nextRefunds = ['status' => 'COMPLETED'];
        if ($order['vault'] && $ending['status'] === 'COMPLETED') {
            $token = $this->keep($order['source'] === 'card' ? 'card' : 'paypal', $id);
            $this->orders[$id]['vaulted'] = $token;
        }
    }

    /**
     * A refund of a capture.
     *
     * @param  string  $captureId  The capture.
     * @param  array<array-key, mixed>  $data  The body.
     */
    private function refunded(string $captureId, array $data): PromiseInterface
    {
        if (strlen(is_string($data['custom_id'] ?? null) ? $data['custom_id'] : '') > self::CUSTOM_ID_MAX_LENGTH) {
            return self::issue(400, 'INVALID_REQUEST', 'INVALID_STRING_MAX_LENGTH');
        }
        foreach ($this->orders as $id => $order) {
            foreach ($order['captures'] as $index => $capture) {
                if ($capture['id'] !== $captureId) {
                    continue;
                }
                $captured = self::cents($capture['amount']['value']);
                $given = array_sum(array_map(static fn (array $made): int => $made['status'] === 'FAILED' ? 0 : self::cents($made['amount']['value']), array_values(array_filter($order['refunds'], static fn (array $made): bool => str_ends_with($made['links'][1]['href'] ?? '', '/'.$captureId)))));
                $asked = isset($data['amount']['value']) ? self::cents((string) $data['amount']['value']) : $captured - $given;
                if ($given >= $captured) {
                    return self::issue(422, 'UNPROCESSABLE_ENTITY', 'CAPTURE_FULLY_REFUNDED');
                }
                if ($given + $asked > $captured) {
                    return self::issue(422, 'UNPROCESSABLE_ENTITY', 'REFUND_AMOUNT_EXCEEDED');
                }
                $ending = $capture['refunds_end'];
                if (isset($ending['issue'])) {
                    return self::issue(422, 'UNPROCESSABLE_ENTITY', $ending['issue']);
                }
                $reference = str_replace(',', ':', is_string($data['custom_id'] ?? null) ? $data['custom_id'] : '');
                $this->givenBack[$reference] = ($this->givenBack[$reference] ?? 0) + 1;
                $refundId = $this->id();
                $refund = [
                    'id' => $refundId,
                    'status' => $ending['status'],
                    'amount' => ['currency_code' => $capture['amount']['currency_code'], 'value' => sprintf('%d.%02d', intdiv($asked, 100), $asked % 100)],
                    'custom_id' => $data['custom_id'] ?? null,
                    'create_time' => '2027-01-15T09:00:00Z',
                    'update_time' => '2027-01-15T09:00:01Z',
                    'links' => [
                        ['href' => self::LINK_HOST.'/v2/payments/refunds/'.$refundId, 'rel' => 'self', 'method' => 'GET'],
                        ['href' => self::LINK_HOST.'/v2/payments/captures/'.$captureId, 'rel' => 'up', 'method' => 'GET'],
                    ],
                ];
                $this->orders[$id]['refunds'][] = $refund;
                $this->orders[$id]['captures'][$index]['status'] = $given + $asked === $captured ? 'REFUNDED' : 'PARTIALLY_REFUNDED';

                // The library asks for the minimal answer, which the sandbox gives as the refund's id, status and links alone.
                return self::json(['id' => $refundId, 'status' => $ending['status'], 'links' => $refund['links']], 201);
            }
        }

        return self::notFound();
    }

    /**
     * An amount PayPal writes, such as "18.00", in cents.
     *
     * @param  string  $value  The amount.
     */
    private static function cents(string $value): int
    {
        [$whole, $part] = [...explode('.', $value), '0'];

        return (int) $whole * 100 + (int) str_pad(substr($part, 0, 2), 2, '0');
    }

    /**
     * A new setup token.
     *
     * @param  array<array-key, mixed>  $data  The body.
     */
    private function createdSetup(array $data): PromiseInterface
    {
        $card = isset($data['payment_source']['card']);
        if (! $card && ! isset($data['payment_source']['paypal']['experience_context']['return_url'], $data['payment_source']['paypal']['experience_context']['cancel_url'])) {
            // The sandbox makes a setup token for a PayPal account only with both ways back.
            return self::issue(400, 'INVALID_REQUEST', 'MISSING_REQUIRED_PARAMETER');
        }
        $action = $data['payment_source']['paypal']['experience_context']['user_action'] ?? null;
        if ($action !== null && ! in_array($action, ['SETUP_NOW', 'CONTINUE'], true)) {
            // A setup token takes the vault's own user actions; the sandbox refuses an order's PAY_NOW so.
            return self::json(['name' => 'INVALID_REQUEST', 'message' => 'Request is not well-formed, syntactically incorrect, or violates schema.', 'debug_id' => 'f3383268ea1f1', 'details' => [['field' => '/payment_source/paypal/experience_context/user_action', 'value' => $action, 'location' => 'body', 'issue' => 'INVALID_PARAMETER_VALUE', 'description' => 'the value of a field is invalid.']], 'links' => []], 400);
        }
        if ($card && isset($data['payment_source']['card']['number'])) {
            return self::issue(400, 'INVALID_REQUEST', 'MISSING_REQUIRED_PARAMETER');
        }
        $id = $this->id();
        $checked = isset($data['payment_source']['card']['verification_method']);
        $context = $data['payment_source']['card']['experience_context'] ?? null;
        $unapprovable = $card && $checked && ! isset($context['return_url'], $context['cancel_url']);
        $this->setups[$id] = $card ? [
            'unapprovable' => $unapprovable,
            'id' => $id,
            'customer' => ['id' => self::CUSTOMER_ID],
            'status' => 'PAYER_ACTION_REQUIRED',
            'payment_source' => ['card' => (object) []],
            'links' => [['href' => PayPalSettings::API[PayPalSettings::SANDBOX].'/v3/vault/setup-tokens/'.$id, 'rel' => 'self', 'method' => 'GET']],
        ] : [
            'id' => $id,
            'status' => 'PAYER_ACTION_REQUIRED',
            'payment_source' => ['paypal' => ['usage_type' => 'MERCHANT']],
            'links' => [
                ['href' => self::LINK_HOST.'/v3/vault/setup-tokens/'.$id, 'rel' => 'self', 'method' => 'GET', 'encType' => 'application/json'],
                ['href' => 'https://www.sandbox.paypal.com/agreements/approve?approval_session_id='.$id, 'rel' => 'approve', 'method' => 'GET', 'encType' => 'application/json'],
            ],
        ];

        return self::json(array_diff_key($this->setups[$id], ['unapprovable' => true]), 201);
    }

    /**
     * A payment token made from an approved setup token.
     *
     * @param  array<array-key, mixed>  $data  The body.
     */
    private function vaulted(array $data): PromiseInterface
    {
        $setup = $data['payment_source']['token']['id'] ?? null;
        if (! is_string($setup) || ! isset($this->setups[$setup]) || ($data['payment_source']['token']['type'] ?? null) !== 'SETUP_TOKEN') {
            return self::notFound();
        }
        $before = array_search($setup, array_column($this->vault, 'from'), true);
        if ($this->setups[$setup]['status'] === 'VAULTED' && $before !== false) {
            // The sandbox answers a setup token made into a method again with the same method.
            return self::json($this->paymentToken((string) array_keys($this->vault)[$before]), 200);
        }
        if ($this->setups[$setup]['status'] !== 'APPROVED') {
            return self::issue(422, 'UNPROCESSABLE_ENTITY', 'SETUP_TOKEN_NOT_APPROVED');
        }
        $token = $this->keep(isset($this->setups[$setup]['customer']) ? 'card' : 'paypal', $setup);
        $this->setups[$setup]['status'] = 'VAULTED';

        return self::json($this->paymentToken($token), 201);
    }

    /**
     * The vault keeps a method, and the charges of the next method saved end as a test said.
     *
     * @param  string  $type  `paypal` or `card`.
     * @param  string  $from  The setup token or the order it came from.
     * @return string Its token.
     */
    private function keep(string $type, string $from): string
    {
        $token = 'v'.strtolower($this->id());
        $this->vault[$token] = ['type' => $type, 'from' => $from];
        if ($this->nextMethodEnding !== null) {
            $this->methodEndings[$token] = $this->nextMethodEnding;
            $this->nextMethodEnding = null;
        }

        return $token;
    }

    /**
     * A payment token as PayPal's vault shows it.
     *
     * @param  string  $token  Its token.
     * @return array<string, mixed>
     */
    private function paymentToken(string $token): array
    {
        $source = $this->vault[$token]['type'] === 'card'
            ? ['card' => self::card()]
            : ['paypal' => ['email_address' => 'payer@example.org', 'usage_type' => 'MERCHANT']];

        return ['id' => $token, 'customer' => ['id' => self::CUSTOMER_ID], 'payment_source' => $source];
    }

    /**
     * The hints of the card the payer types into the card fields, as PayPal shows a card.
     *
     * @return array<string, string>
     */
    private static function card(): array
    {
        return ['brand' => 'VISA', 'last_digits' => '4242', 'expiry' => '2030-07'];
    }

    /**
     * A saved account deleted.
     *
     * @param  string  $token  Its token.
     */
    private function deleted(string $token): PromiseInterface
    {
        if (isset($this->deletedMethods[$token])) {
            // The sandbox answers a delete of a method it deleted before as it answered the first.
            return Factory::response('', 204);
        }
        if (! isset($this->vault[$token])) {
            return self::notFound();
        }
        unset($this->vault[$token]);
        $this->deletedMethods[$token] = true;

        return Factory::response('', 204);
    }

    /**
     * An order as PayPal shows it.
     *
     * @param  string  $id  The order.
     * @return array<string, mixed>
     */
    private function order(string $id): array
    {
        $order = $this->orders[$id];
        $captures = array_map(static fn (array $capture): array => array_diff_key($capture, ['refunds_end' => true]), $order['captures']);
        $payments = array_filter(['captures' => $captures, 'refunds' => $order['refunds']], static fn (array $list): bool => $list !== []);
        $type = $order['source'] === 'card' ? 'card' : 'paypal';
        $source = $type === 'card' ? ['brand' => 'VISA', 'last_digits' => '4242'] : ['email_address' => 'payer@example.org', 'account_id' => 'QYR5Z8XDVJNXQ'];
        if (isset($order['vaulted'])) {
            $source['attributes'] = ['vault' => ['id' => $order['vaulted'], 'status' => 'VAULTED', 'customer' => ['id' => self::CUSTOMER_ID]]];
        }

        return [
            'id' => $id,
            'intent' => 'CAPTURE',
            'status' => $order['status'],
            ...($order['source'] === 'none' ? [] : ['payment_source' => [$type => $source]]),
            'purchase_units' => [[...$order['unit'], ...($payments === [] ? [] : ['payments' => $payments])]],
            'links' => [['href' => PayPalSettings::API[PayPalSettings::SANDBOX].'/v2/checkout/orders/'.$id, 'rel' => 'self', 'method' => 'GET']],
        ];
    }

    /**
     * A capture or a refund as PayPal's read shows it: one a test said it shows, or one an order holds.
     *
     * @param  string  $type  `capture` or `refund`.
     * @param  string  $id  Its id.
     */
    private function payment(string $type, string $id): PromiseInterface
    {
        if (isset($this->shown[$type][$id])) {
            return self::json($this->shown[$type][$id]);
        }
        foreach ($this->orders as $order) {
            foreach ($type === 'capture' ? $order['captures'] : $order['refunds'] as $payment) {
                if ($payment['id'] === $id) {
                    return self::json(array_diff_key($payment, ['refunds_end' => true]));
                }
            }
        }

        return self::notFound();
    }

    /**
     * A dispute as PayPal's Customer Disputes API shows it, to the access token it issued.
     *
     * @param  Request  $request  The request.
     * @param  string  $id  The dispute's id.
     */
    private function disputeRead(Request $request, string $id): PromiseInterface
    {
        if ($request->method() !== 'GET' || ! $request->hasHeader('Authorization', 'Bearer '.self::ACCESS_TOKEN)) {
            return self::json(['error' => 'invalid_token', 'error_description' => 'The token passed in was not found in the system'], 401);
        }
        if ($this->failing) {
            return self::json(['name' => 'INTERNAL_SERVER_ERROR', 'message' => 'An internal server error occurred.', 'debug_id' => '90957fca61723'], 500);
        }

        return isset($this->shown['dispute'][$id]) ? self::json($this->shown['dispute'][$id]) : self::notFound();
    }

    /**
     * A page of the transaction search, as PayPal's Transaction Search API answers it to the access token it
     * issued: the transactions made from its start to its end, in the order they were made, which may be at
     * most 31 days apart, a page of `page_size` from `page`, with the count of pages.
     *
     * @param  Request  $request  The request.
     */
    private function searched(Request $request): PromiseInterface
    {
        if ($request->method() !== 'GET' || ! $request->hasHeader('Authorization', 'Bearer '.self::ACCESS_TOKEN)) {
            return self::json(['error' => 'invalid_token', 'error_description' => 'The token passed in was not found in the system'], 401);
        }
        if ($this->failing) {
            return self::json(['name' => 'INTERNAL_SERVER_ERROR', 'message' => 'An internal server error occurred.', 'debug_id' => '90957fca61724'], 500);
        }
        if ($this->searchTokenRunsOut > 0) {
            $this->searchTokenRunsOut--;

            return self::json(['error' => 'invalid_token', 'error_description' => 'Access Token not found in cache'], 401);
        }
        if ($this->searchRefusal !== null) {
            return self::issue($this->searchRefusal['status'], $this->searchRefusal['name'], $this->searchRefusal['issue']);
        }
        if ($this->nextSearchAnswer !== null) {
            ['status' => $status, 'body' => $body, 'type' => $type] = $this->nextSearchAnswer;
            $this->nextSearchAnswer = null;

            return Factory::response($body, $status, ['Content-Type' => $type]);
        }
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $start = is_string($query['start_date'] ?? null) ? PayPalValues::time($query['start_date']) : null;
        $end = is_string($query['end_date'] ?? null) ? PayPalValues::time($query['end_date']) : null;
        $size = (int) ($query['page_size'] ?? 100);
        $page = (int) ($query['page'] ?? 1);
        $fields = explode(',', is_string($query['fields'] ?? null) ? $query['fields'] : 'transaction_info');
        if ($start === null || $end === null || $end < $start || $end->getTimestamp() - $start->getTimestamp() > 31 * 86_400 || $size < 1 || $size > 500 || $page < 1
            || ($query['balance_affecting_records_only'] ?? 'Y') !== 'Y'
            || array_diff($fields, ['transaction_info', 'payer_info', 'shipping_info', 'auction_info', 'cart_info', 'incentive_info', 'store_info', 'all']) !== []) {
            return self::issue(400, 'INVALID_REQUEST', 'INVALID_REQUEST');
        }
        $made = array_values(array_filter($this->transactions, static function (array $info) use ($start, $end): bool {
            $at = new \DateTimeImmutable((string) $info['transaction_initiation_date']);

            return $at >= $start && $at <= $end;
        }));
        usort($made, static fn (array $one, array $other): int => new \DateTimeImmutable((string) $one['transaction_initiation_date']) <=> new \DateTimeImmutable((string) $other['transaction_initiation_date']));
        $size = $this->searchPageSize ?? $size;
        $pages = (int) ceil(count($made) / $size);
        $shown = array_slice($made, ($page - 1) * $size, $size);
        if ($this->searchRepeats && $page > 1 && $page <= $pages) {
            array_unshift($shown, $made[($page - 1) * $size - 1]);
        }

        return self::json([
            'transaction_details' => array_map(fn (array $info): array => in_array('payer_info', $fields, true) || in_array('all', $fields, true)
                ? ['transaction_info' => $info, 'payer_info' => $this->payers[(string) $info['transaction_id']] ?? ['account_id' => 'QWERTY12ASDFG']]
                : ['transaction_info' => $info], $shown),
            'account_number' => self::ACCOUNT_NUMBER,
            'start_date' => $query['start_date'],
            'end_date' => $query['end_date'],
            'last_refreshed_datetime' => $end->format('Y-m-d\\TH:i:sO'),
            'page' => $page,
            'total_items' => count($made),
            'total_pages' => $pages,
            'links' => [['href' => self::LINK_HOST.'/v1/reporting/transactions?page='.$page, 'rel' => 'self', 'method' => 'GET']],
        ]);
    }

    /**
     * The searches made, each as its query.
     *
     * @return list<array<array-key, mixed>>
     */
    public function searches(): array
    {
        $searches = [];
        foreach ($this->requestsTo('GET', PayPalSettings::API[PayPalSettings::SANDBOX].'/v1/reporting/transactions') as $request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $searches[] = $query;
        }

        return $searches;
    }

    /**
     * The answer of the legacy confirmation address.
     *
     * @param  Request  $request  The request.
     */
    private function confirmed(Request $request): PromiseInterface
    {
        $body = $request->body();
        $prefix = 'cmd=_notify-validate&';
        $genuine = $request->method() === 'POST' && str_starts_with($body, $prefix) && in_array(substr($body, strlen($prefix)), $this->sent, true);

        return Factory::response($genuine ? 'VERIFIED' : 'INVALID', 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    /**
     * A new id of PayPal's form: seventeen capital letters and digits, the first a letter as PayPal's are,
     * then eight random letters and the count made in eight digits, so no id is all digits and none holds a
     * run of digits long enough to be read as a card's number.
     */
    private function id(): string
    {
        $this->made++;

        return chr(65 + random_int(0, 25)).strtoupper(strtr(bin2hex(random_bytes(4)), '0123456789', 'ghijklmnop')).sprintf('%08d', $this->made);
    }

    /**
     * Whether an answer is PayPal failing on its side, a status of 500 or more.
     *
     * @param  PromiseInterface  $answer  The answer.
     */
    private static function failedOnItsSide(PromiseInterface $answer): bool
    {
        $response = $answer->wait();

        return $response instanceof ResponseInterface && $response->getStatusCode() >= 500;
    }

    /**
     * A JSON answer.
     *
     * @param  array<string, mixed>  $body  The body.
     * @param  int  $status  The status.
     */
    private static function json(array $body, int $status = 200): PromiseInterface
    {
        return Factory::response((string) json_encode($body, JSON_UNESCAPED_SLASHES), $status, ['Content-Type' => 'application/json']);
    }

    /**
     * A call PayPal turned down, with its error's name and its issue.
     *
     * @param  int  $status  The status.
     * @param  string  $name  The error's name.
     * @param  string  $issue  The issue.
     */
    private static function issue(int $status, string $name, string $issue): PromiseInterface
    {
        return self::json(['name' => $name, 'details' => [['issue' => $issue, 'description' => 'The request was not processed.']], 'message' => 'The requested action could not be performed.', 'debug_id' => 'f1d1b2a3c4e5'], $status);
    }

    /**
     * The answer PayPal's sandbox gives a capture that names a vault id the account does not hold.
     */
    private static function denied(): PromiseInterface
    {
        return self::json(['name' => 'NOT_AUTHORIZED', 'details' => [['issue' => 'PERMISSION_DENIED', 'description' => 'You do not have permission to access or perform operations on this resource.']], 'message' => 'Authorization failed due to insufficient permissions.', 'debug_id' => 'f1d1b2a3c4e6', 'links' => [['href' => 'https://developer.paypal.com/api/rest/reference/orders/v2/errors/#PERMISSION_DENIED', 'rel' => 'information_link', 'method' => 'GET']]], 403);
    }

    /**
     * An answer for a thing PayPal does not have.
     */
    private static function notFound(): PromiseInterface
    {
        return self::json(['name' => 'RESOURCE_NOT_FOUND', 'details' => [['issue' => 'INVALID_RESOURCE_ID', 'description' => 'Specified resource ID does not exist.']], 'message' => 'The specified resource does not exist.'], 404);
    }
}
