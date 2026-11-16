<?php

declare(strict_types=1);

namespace Plugins\PayPal\Tests;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Plugins\PayPal\PayPalSettings;
use Psr\Http\Message\ResponseInterface;

/**
 * PayPal's sandbox as its Orders v2, Payments v2, Vault v3, OAuth and legacy notification references
 * document it, faked in Laravel's HTTP client from recorded shapes, with a payer who can approve a
 * checkout on PayPal's pages and a company that counts what it took.
 *
 * A POST that carries `PayPal-Request-Id` is answered, when the same id comes again for the same call, with
 * what it answered the first time, and does nothing more, as PayPal documents; an answer of PayPal failing
 * on its side is not kept, so the same call sent again is made again. An order waits for the payer
 * (`PAYER_ACTION_REQUIRED`) until it is approved, and is then captured once: a second capture under
 * another id is `ORDER_ALREADY_CAPTURED`. A test chooses how an order's capture ends, how the refunds of
 * the next capture end, and whether a capture fails on PayPal's side before or after it took the money.
 * A refund is held to what is left of its capture after the refunds made of it before, and the capture
 * is marked refunded in part or in whole. A `custom_id` past PayPal's 127 characters is turned away, as
 * its references write. A setup token's approval page is on `sandbox.paypal.com`, as PayPal's guide to
 * saving an account shows it.
 *
 * An order or a setup token made for PayPal's card fields carries a card as its payment source, and
 * waits until the payer types a card into the fields and submits them, which {@see approve()} stands for;
 * the vault then keeps a card, shown by its brand, last four digits and expiry. An order made with no
 * payment source, to charge a saved method, is `CREATED`, and is captured only with a vault id it holds
 * as its payment source and a stored credential the merchant started: a vault id it does not hold is
 * turned down with `INVALID_VAULT_ID`, as PayPal's Orders v2 errors give it, and a test chooses how the
 * charges of the next method saved end ({@see nextMethodChargesEndWith()}). A test can also have PayPal answer the next call of a type as it says
 * ({@see answerNext()}), act on the next capture or refund and lose its answer on the way back
 * ({@see losesNextAnswer()}), or change an order between the plugin's read of it and its capture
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

    /** @var array<string, array{status: string, issue?: string}> How the charges of each saved method end, by its token. */
    private array $methodEndings = [];

    /** @var ?array{status: string, issue?: string} How the charges of the next method saved are to end. */
    private ?array $nextMethodEnding = null;

    /** @var array<string, array{status: string, issue?: string}> How each order's capture is to end, by its id. */
    private array $endings = [];

    /** @var array<string, PromiseInterface> What each request id was answered, by call and id. */
    private array $answered = [];

    /** @var array<string, int> How many times money was taken, by the system's reference. */
    private array $taken = [];

    /** @var array<string, int> How many times money was given back, or began to be, by the refund's reference. */
    private array $givenBack = [];

    /** @var array{status: string, issue?: string} How the refunds of the next capture are to end. */
    private array $nextRefunds = ['status' => 'COMPLETED'];

    /** @var list<string> The legacy notifications it sent, byte for byte. */
    private array $sent = [];

    /** How the next legacy confirmation fails: `unreachable`, `unavailable`, or null for none. */
    private ?string $confirmationFault = null;

    /** How many ids it has made. */
    private int $made = 0;

    /**
     * Fake the client.
     */
    public function __construct()
    {
        $this->http = new Factory;
        $this->http->fake(fn (Request $request): PromiseInterface => $this->answer($request));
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
            $this->setups[$id]['status'] = 'APPROVED';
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
    public function answerNext(string $method, string $path, int $status, string $body, string $type = 'application/json'): void
    {
        $this->nextAnswers[] = ['method' => $method, 'path' => $path, 'status' => $status, 'body' => $body, 'type' => $type];
    }

    /**
     * PayPal acts on the next call of a type, keeps its answer under the call's request id as it does for
     * any answer, and the answer is lost on the way back: the plugin sees no answer in time.
     *
     * @param  string  $call  `capture` or `refund`.
     */
    public function losesNextAnswer(string $call): void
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
     * Say how an order's capture ends: a capture status, or an issue PayPal turns it down with.
     *
     * @param  string  $orderId  The order.
     * @param  string  $status  COMPLETED, PENDING, DECLINED or FAILED; ignored when an issue is given.
     * @param  ?string  $issue  The issue of a 422 answer.
     */
    public function endWith(string $orderId, string $status, ?string $issue = null): void
    {
        $this->endings[$orderId] = $issue === null ? ['status' => $status] : ['status' => $status, 'issue' => $issue];
    }

    /**
     * Say how the charges made with the payer away to the next method the vault keeps end: a capture
     * status, or an issue PayPal turns them down with.
     *
     * @param  string  $status  COMPLETED, PENDING, DECLINED or FAILED; ignored when an issue is given.
     * @param  ?string  $issue  The issue of a 422 answer.
     */
    public function nextMethodChargesEndWith(string $status, ?string $issue = null): void
    {
        $this->nextMethodEnding = $issue === null ? ['status' => $status] : ['status' => $status, 'issue' => $issue];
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
        return array_values(array_map(static fn (array $pair): Request => $pair[0], $this->http->recorded()->all()));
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
     * The answer to one request, as the documentation gives it.
     *
     * @param  Request  $request  The request.
     */
    private function answer(Request $request): PromiseInterface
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
        if ($url === PayPalSettings::LEGACY_CONFIRMATION[PayPalSettings::SANDBOX]) {
            return $this->confirmed($request);
        }
        if ($url === 'https://'.PayPalSettings::CERTIFICATE_HOST[PayPalSettings::SANDBOX].'/v1/notifications/certs/'.self::CERTIFICATE_ID && $this->certificate !== null) {
            return Factory::response($this->certificate, 200, ['Content-Type' => 'application/x-x509-ca-cert']);
        }
        $api = PayPalSettings::API[PayPalSettings::SANDBOX];
        if (! str_starts_with($url, $api.'/')) {
            return Factory::response('', 404);
        }
        $path = substr($url, strlen($api));
        if ($this->failing) {
            return self::json(['name' => 'INTERNAL_SERVER_ERROR', 'message' => 'An internal server error occurred.', 'debug_id' => '90957fca61718'], 500);
        }
        if ($path === '/v1/oauth2/token') {
            return $request->hasHeader('Authorization', 'Basic '.base64_encode(self::CLIENT_ID.':'.self::CLIENT_SECRET))
                ? self::json(['scope' => 'https://uri.paypal.com/services/payments/payment', 'access_token' => self::ACCESS_TOKEN, 'token_type' => 'Bearer', 'app_id' => 'APP-80W284485P519543T', 'expires_in' => 32400, 'nonce' => '2026-01-01T00:00:00Zabc'])
                : self::json(['error' => 'invalid_client', 'error_description' => 'Client Authentication failed'], 401);
        }
        if (! $request->hasHeader('Authorization', 'Bearer '.self::ACCESS_TOKEN)) {
            return self::json(['name' => 'AUTHENTICATION_FAILURE', 'message' => 'Authentication failed due to invalid authentication credentials or a missing Authorization header.'], 401);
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

            return Factory::failedConnection('Operation timed out after 10000 milliseconds with 0 bytes received')($request);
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
            $method === 'POST' && $path === '/v3/vault/setup-tokens' => $this->createdSetup($data),
            $method === 'GET' && preg_match('#^/v3/vault/setup-tokens/([A-Z0-9]+)$#', $path, $id) === 1 => isset($this->setups[$id[1]]) ? self::json($this->setups[$id[1]]) : self::notFound(),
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
            || ($source === 'paypal' && (! is_array($context) || ! isset($context['return_url'], $context['cancel_url'])))
            || ($source === 'card' && isset($data['payment_source']['card']['number']))) {
            return self::issue(400, 'INVALID_REQUEST', 'MISSING_REQUIRED_PARAMETER');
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
            ! isset($this->vault[$token]) => 'INVALID_VAULT_ID',
            $this->vault[$token]['type'] !== $type => 'MISMATCHED_VAULT_ID_TO_PAYMENT_SOURCE',
            default => null,
        };

        return ['type' => $type, 'token' => $token, 'issue' => $issue];
    }

    /**
     * PayPal captures an order, ending as a test said.
     *
     * @param  string  $id  The order.
     * @param  array{status: string, issue?: string}  $ending  How the capture ends.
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
                $given = array_sum(array_map(static fn (array $made): int => $made['status'] === 'FAILED' ? 0 : self::cents($made['amount']['value']), array_values(array_filter($order['refunds'], static fn (array $made): bool => str_ends_with($made['links'][0]['href'] ?? '', '/'.$captureId)))));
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
                $refund = [
                    'id' => $this->id(),
                    'status' => $ending['status'],
                    'amount' => ['currency_code' => $capture['amount']['currency_code'], 'value' => sprintf('%d.%02d', intdiv($asked, 100), $asked % 100)],
                    'custom_id' => $data['custom_id'] ?? null,
                    'create_time' => '2027-01-15T09:00:00Z',
                    'update_time' => '2027-01-15T09:00:01Z',
                    'links' => [['href' => PayPalSettings::API[PayPalSettings::SANDBOX].'/v2/payments/captures/'.$captureId, 'rel' => 'up', 'method' => 'GET']],
                ];
                $this->orders[$id]['refunds'][] = $refund;
                $this->orders[$id]['captures'][$index]['status'] = $given + $asked === $captured ? 'REFUNDED' : 'PARTIALLY_REFUNDED';

                return self::json($refund, 201);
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
        if (! $card && ! is_array($data['payment_source']['paypal']['experience_context'] ?? null)) {
            return self::issue(400, 'INVALID_REQUEST', 'MISSING_REQUIRED_PARAMETER');
        }
        if ($card && isset($data['payment_source']['card']['number'])) {
            return self::issue(400, 'INVALID_REQUEST', 'MISSING_REQUIRED_PARAMETER');
        }
        $id = $this->id();
        $this->setups[$id] = $card ? [
            'id' => $id,
            'customer' => ['id' => 'customer_4029352050'],
            'status' => 'PAYER_ACTION_REQUIRED',
            'payment_source' => ['card' => (object) []],
            'links' => [['href' => PayPalSettings::API[PayPalSettings::SANDBOX].'/v3/vault/setup-tokens/'.$id, 'rel' => 'self', 'method' => 'GET']],
        ] : [
            'id' => $id,
            'status' => 'PAYER_ACTION_REQUIRED',
            'payment_source' => ['paypal' => ['usage_type' => 'MERCHANT']],
            'links' => [['href' => 'https://sandbox.paypal.com/agreements/approve?approval_session_id='.$this->id(), 'rel' => 'approve', 'method' => 'GET']],
        ];

        return self::json($this->setups[$id], 201);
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
        if ($this->setups[$setup]['status'] !== 'APPROVED') {
            return self::issue(422, 'UNPROCESSABLE_ENTITY', 'SETUP_TOKEN_NOT_APPROVED');
        }
        $token = $this->keep(isset($this->setups[$setup]['customer']) ? 'card' : 'paypal', $setup);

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

        return ['id' => $token, 'customer' => ['id' => 'customer_4029352050'], 'payment_source' => $source];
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
        if (! isset($this->vault[$token])) {
            return self::notFound();
        }
        unset($this->vault[$token]);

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
            $source['attributes'] = ['vault' => ['id' => $order['vaulted'], 'status' => 'VAULTED', 'customer' => ['id' => 'customer_4029352050']]];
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
     * An answer for a thing PayPal does not have.
     */
    private static function notFound(): PromiseInterface
    {
        return self::json(['name' => 'RESOURCE_NOT_FOUND', 'details' => [['issue' => 'INVALID_RESOURCE_ID', 'description' => 'Specified resource ID does not exist.']], 'message' => 'The specified resource does not exist.'], 404);
    }
}
