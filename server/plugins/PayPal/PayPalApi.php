<?php

declare(strict_types=1);

namespace Plugins\PayPal;

use apimatic\jsonmapper\JsonMapperException;
use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;
use Core\Exceptions\AuthValidationException;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use PaypalServerSdkLib\Authentication\ClientCredentialsAuthCredentialsBuilder;
use PaypalServerSdkLib\Environment;
use PaypalServerSdkLib\Exceptions\ApiException;
use PaypalServerSdkLib\Http\ApiResponse;
use PaypalServerSdkLib\Models\OrderCaptureRequest;
use PaypalServerSdkLib\Models\OrderRequest;
use PaypalServerSdkLib\Models\PaymentTokenRequest;
use PaypalServerSdkLib\Models\RefundRequest;
use PaypalServerSdkLib\Models\SetupTokenRequest;
use PaypalServerSdkLib\PaypalServerSdkClient;
use PaypalServerSdkLib\PaypalServerSdkClientBuilder;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * PayPal's REST API through PayPal's own library, `paypal/paypal-server-sdk`, and, by Laravel's HTTP
 * client, its legacy notifications' confirmation address, its signing certificates, the read of a
 * dispute and the transaction search, which the library does not cover. It is the one class of the plugin that calls the library: the rest of the plugin builds
 * the library's request models and reads PayPal's answers as PayPal writes them.
 *
 * The library makes the REST calls, writes the requests and reads the answers, and chooses the address
 * of the environment it is told, which is always stated from the `sandbox` setting and never left to the
 * library's own default. It gets the access token with the app's client id and secret, keeps it in the
 * library's client for as long as this object lives, and gets another a minute before PayPal says it runs
 * out. When it gets none, whether PayPal refused the credentials, failed or could not be reached, it sends
 * nothing else, and the call is refused. The library's client is made again whenever the environment or the credentials change. A call that
 * moves money carries `PayPal-Request-Id`, which PayPal documents as the idempotency key of a POST: a
 * repeat answers what the first did and does nothing again.
 *
 * The library verifies the certificate, and nothing the plugin passes turns that off. It takes a time
 * limit for one request, which is held inside the registry's limit on one plugin call, and it is told to
 * try nothing again, since a second try would pass that limit. It reads a whole answer before it can be
 * checked, so an answer past the size limit is refused once read. The library follows a redirect, and
 * cannot be told not to; every address it calls is PayPal's own, fixed for the environment.
 *
 * A call that cannot reach PayPal in time is a time-out fault, and an answer past the size limit, or one
 * the library cannot read as PayPal's documented shape, a fault. An answer that is not JSON where JSON is
 * documented is kept as an answer not understood, whose status alone says whether PayPal acted. The one
 * refusal this class gives is for an access token the library did not get, before anything else is sent;
 * the plugin's own test asks for a token itself, and so tells a refusal of the credentials from PayPal out
 * of reach. No
 * credential or token is ever in a refusal, a fault or the log, and the library is given no logger.
 *
 * Every other call out, through Laravel's client, verifies the certificate, follows no redirect, takes
 * HTTPS alone, and gives up past the same time limit and size limit.
 */
final class PayPalApi
{
    /** The most seconds one request may take, inside the registry's limit on one plugin call. */
    public const int TIMEOUT_SECONDS = 10;

    /** The largest answer taken. */
    public const int MAXIMUM_BYTES = 1_000_000;

    /** How long before PayPal's own end an access token stops being used, in seconds. */
    public const int TOKEN_MARGIN_SECONDS = 60;

    /** The most records one page of the transaction search holds, the most PayPal documents. */
    public const int SEARCH_PAGE_SIZE = 500;

    /** The groups of fields the transaction search answers unless more are asked for: each transaction's details. */
    public const string SEARCH_FIELDS = 'transaction_info';

    /** The user agent a confirmation is sent with, as PayPal asks of a listener. */
    public const string USER_AGENT = 'MakerHome-PayPal-Listener';

    /** Takes the place of the library's controllers, in a test; null in use. */
    private ?\Closure $library;

    /** The library's client, which keeps the access token. */
    private ?PaypalServerSdkClient $client = null;

    /** A digest of the environment and the credentials the client was made for. */
    private ?string $clientFor = null;

    /** The access token kept for the calls the library does not cover; null before the first. */
    private ?string $token = null;

    /** A digest of the environment and the credentials the kept token was given for. */
    private ?string $tokenFor = null;

    /** The moment the kept token stops being used: {@see TOKEN_MARGIN_SECONDS} before PayPal says it runs out. */
    private ?\DateTimeImmutable $tokenUntil = null;

    /**
     * The library's controllers are taken as a callable, a value with a default, so that the registry reads
     * it as nothing the container gives.
     *
     * @param  Factory  $http  Laravel's HTTP client, for the calls the library does not cover.
     * @param  ClockInterface  $clock  When a kept access token stops being used.
     * @param  ?callable  $library  Takes the place of the library's controllers, in a test: given the name of
     *                              a controller's method and its options, it answers as that method does,
     *                              with the library's answer or its exception. Null in use.
     */
    public function __construct(
        private readonly Factory $http,
        private readonly ClockInterface $clock,
        ?callable $library = null,
    ) {
        $this->library = $library === null ? null : \Closure::fromCallable($library);
    }

    /**
     * Ask PayPal for an access token with the app's credentials, which proves them and changes nothing.
     *
     * @param  PayPalSettings  $settings  The settings, which {@see PayPalSettings::callRefusal()} passed.
     * @return true|Refusal A refusal with code `unavailable` when PayPal refuses the credentials, fails, or
     *                      answers otherwise than its documentation gives.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When its answer is past the size limit.
     */
    public function checkCredentials(PayPalSettings $settings): true|Refusal
    {
        $basic = 'Basic '.base64_encode($settings->clientId.':'.$settings->clientSecret);
        $answer = $this->call($settings, 'the access token', 'requestToken', ['authorization' => $basic]);
        if ($answer instanceof Refusal) {
            return $answer;
        }
        if ($answer->status !== 400 && $answer->status !== 401 && ! $answer->succeeded()) {
            return $answer->unavailable('the access token');
        }
        if (! $answer->succeeded()) {
            return new Refusal(RefusalCode::Unavailable, 'PayPal refused the app\'s client id and secret (status '.$answer->status.'). Check them on the plugin\'s settings, and that they are for the environment set.', 'The payment company refused the plugin\'s credentials.');
        }
        $token = $answer->body['access_token'] ?? null;
        $seconds = $answer->body['expires_in'] ?? null;
        if (! is_string($token) || preg_match('/^[\x21-\x7E]{10,4000}$/', $token) !== 1 || ! is_int($seconds) || $seconds <= self::TOKEN_MARGIN_SECONDS) {
            return new Refusal(RefusalCode::Unavailable, 'PayPal\'s answer for an access token is not what its documentation gives.', 'The payment company did not answer as its documentation gives.');
        }

        return true;
    }

    /**
     * Create an order (Orders v2).
     *
     * @param  PayPalSettings  $settings  The settings, which {@see PayPalSettings::callRefusal()} passed.
     * @param  OrderRequest  $order  The order.
     * @param  string  $requestId  The idempotency key.
     * @return PayPalResponse|Refusal The answer whatever its status; a refusal with code `unavailable` when no
     *                                token could be got, so nothing else was sent.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When its answer is past the size limit, or not of its documented shape.
     */
    public function createOrder(PayPalSettings $settings, OrderRequest $order, string $requestId): PayPalResponse|Refusal
    {
        return $this->call($settings, 'POST /v2/checkout/orders', 'createOrder', ['body' => $order, 'paypalRequestId' => $requestId]);
    }

    /**
     * Read an order.
     *
     * @param  PayPalSettings  $settings  The settings, which {@see PayPalSettings::callRefusal()} passed.
     * @param  string  $id  PayPal's id for the order.
     * @return PayPalResponse|Refusal As {@see createOrder()}.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When its answer is past the size limit, or not of its documented shape.
     */
    public function getOrder(PayPalSettings $settings, string $id): PayPalResponse|Refusal
    {
        return $this->call($settings, 'GET /v2/checkout/orders/{id}', 'getOrder', ['id' => $id]);
    }

    /**
     * Capture an order.
     *
     * @param  PayPalSettings  $settings  The settings, which {@see PayPalSettings::callRefusal()} passed.
     * @param  string  $id  PayPal's id for the order.
     * @param  OrderCaptureRequest  $capture  The capture: empty for an order the payer approved, or the saved
     *                                        method it is paid with.
     * @param  string  $requestId  The idempotency key.
     * @return PayPalResponse|Refusal As {@see createOrder()}.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When its answer is past the size limit, or not of its documented shape.
     */
    public function captureOrder(PayPalSettings $settings, string $id, OrderCaptureRequest $capture, string $requestId): PayPalResponse|Refusal
    {
        return $this->call($settings, 'POST /v2/checkout/orders/{id}/capture', 'captureOrder', ['id' => $id, 'body' => $capture, 'paypalRequestId' => $requestId]);
    }

    /**
     * Refund a capture (Payments v2).
     *
     * @param  PayPalSettings  $settings  The settings, which {@see PayPalSettings::callRefusal()} passed.
     * @param  string  $captureId  PayPal's id for the capture.
     * @param  RefundRequest  $refund  The refund.
     * @param  string  $requestId  The idempotency key.
     * @return PayPalResponse|Refusal As {@see createOrder()}.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When its answer is past the size limit, or not of its documented shape.
     */
    public function refundCapture(PayPalSettings $settings, string $captureId, RefundRequest $refund, string $requestId): PayPalResponse|Refusal
    {
        return $this->call($settings, 'POST /v2/payments/captures/{id}/refund', 'refundCapturedPayment', ['captureId' => $captureId, 'body' => $refund, 'paypalRequestId' => $requestId]);
    }

    /**
     * Read a capture (Payments v2).
     *
     * @param  PayPalSettings  $settings  The settings, which {@see PayPalSettings::callRefusal()} passed.
     * @param  string  $id  PayPal's id for the capture.
     * @return PayPalResponse|Refusal As {@see createOrder()}.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When its answer is past the size limit, or not of its documented shape.
     */
    public function getCapture(PayPalSettings $settings, string $id): PayPalResponse|Refusal
    {
        return $this->call($settings, 'GET /v2/payments/captures/{id}', 'getCapturedPayment', ['captureId' => $id]);
    }

    /**
     * Read a refund (Payments v2).
     *
     * @param  PayPalSettings  $settings  The settings, which {@see PayPalSettings::callRefusal()} passed.
     * @param  string  $id  PayPal's id for the refund.
     * @return PayPalResponse|Refusal As {@see createOrder()}.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When its answer is past the size limit, or not of its documented shape.
     */
    public function getRefund(PayPalSettings $settings, string $id): PayPalResponse|Refusal
    {
        return $this->call($settings, 'GET /v2/payments/refunds/{id}', 'getRefund', ['refundId' => $id]);
    }

    /**
     * Read a dispute (Customer Disputes v1), which the library does not cover: an access token is asked for
     * with the app's credentials through the library, and the dispute is read with it by Laravel's client,
     * from the environment's own address.
     *
     * @param  PayPalSettings  $settings  The settings, which {@see PayPalSettings::callRefusal()} passed.
     * @param  string  $id  PayPal's id for the dispute.
     * @return PayPalResponse|Refusal As {@see createOrder()}.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When its answer is past the size limit.
     */
    public function getDispute(PayPalSettings $settings, string $id): PayPalResponse|Refusal
    {
        $token = $this->accessToken($settings);
        if ($token instanceof Refusal) {
            return $token;
        }
        $address = PayPalSettings::API[$settings->environment].'/v1/customer/disputes/'.rawurlencode($id);
        $response = $this->send('GET /v1/customer/disputes/{id}', static fn (PendingRequest $request): Response => $request->withToken($token)->acceptJson()->get($address));

        return self::answerOf($response->status(), $response->body(), 'GET /v1/customer/disputes/{id}');
    }

    /**
     * Read one page of the account's transactions over a time (Transaction Search v1), which the library
     * does not cover: the page is read by Laravel's client, from the environment's own address, with an
     * access token kept for the whole of its read ({@see accessToken()}). Only the
     * records that change the account's balance are asked for, with the groups of fields the caller names
     * (their transaction's details alone unless it names more), 500 to a page unless it asks fewer. It
     * only reads.
     *
     * PayPal documents the times as RFC 3339 with seconds, at most 31 days apart, and the search as needing
     * the REST app's Transaction search feature (the scope `https://uri.paypal.com/services/reporting/search/read`).
     *
     * @param  PayPalSettings  $settings  The settings, which {@see PayPalSettings::callRefusal()} passed.
     * @param  string  $token  The access token of the read, which is never logged or kept.
     * @param  \DateTimeImmutable  $from  The first moment.
     * @param  \DateTimeImmutable  $until  The last moment, at most 31 days after the first.
     * @param  int  $page  Which page, from 1.
     * @param  string  $fields  The groups of fields asked for, as PayPal's `fields` names them, joined by commas.
     * @param  int  $pageSize  How many records a page holds, 1 to {@see SEARCH_PAGE_SIZE}.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When its answer is past the size limit.
     */
    public function searchTransactions(PayPalSettings $settings, #[\SensitiveParameter] string $token, \DateTimeImmutable $from, \DateTimeImmutable $until, int $page, string $fields = self::SEARCH_FIELDS, int $pageSize = self::SEARCH_PAGE_SIZE): PayPalResponse
    {
        $utc = new \DateTimeZone('UTC');
        $query = [
            'start_date' => $from->setTimezone($utc)->format('Y-m-d\\TH:i:s\\Z'),
            'end_date' => $until->setTimezone($utc)->format('Y-m-d\\TH:i:s\\Z'),
            'balance_affecting_records_only' => 'Y',
            'fields' => $fields,
            'page_size' => $pageSize,
            'page' => $page,
        ];
        $address = PayPalSettings::API[$settings->environment].'/v1/reporting/transactions';
        $response = $this->send('GET /v1/reporting/transactions', static fn (PendingRequest $request): Response => $request->withToken($token)->acceptJson()->get($address, $query));

        return self::answerOf($response->status(), $response->body(), 'GET /v1/reporting/transactions');
    }

    /**
     * Create a setup token (Vault v3).
     *
     * @param  PayPalSettings  $settings  The settings, which {@see PayPalSettings::callRefusal()} passed.
     * @param  SetupTokenRequest  $setup  The setup token.
     * @param  string  $requestId  The idempotency key.
     * @return PayPalResponse|Refusal As {@see createOrder()}.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When its answer is past the size limit, or not of its documented shape.
     */
    public function createSetupToken(PayPalSettings $settings, SetupTokenRequest $setup, string $requestId): PayPalResponse|Refusal
    {
        return $this->call($settings, 'POST /v3/vault/setup-tokens', 'createSetupToken', ['body' => $setup, 'paypalRequestId' => $requestId]);
    }

    /**
     * Read a setup token.
     *
     * @param  PayPalSettings  $settings  The settings, which {@see PayPalSettings::callRefusal()} passed.
     * @param  string  $id  PayPal's id for the setup token.
     * @return PayPalResponse|Refusal As {@see createOrder()}.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When its answer is past the size limit, or not of its documented shape.
     */
    public function getSetupToken(PayPalSettings $settings, string $id): PayPalResponse|Refusal
    {
        return $this->call($settings, 'GET /v3/vault/setup-tokens/{id}', 'getSetupToken', ['id' => $id]);
    }

    /**
     * Save a payment method in the vault, from an approved setup token.
     *
     * @param  PayPalSettings  $settings  The settings, which {@see PayPalSettings::callRefusal()} passed.
     * @param  PaymentTokenRequest  $token  The payment token.
     * @param  string  $requestId  The idempotency key.
     * @return PayPalResponse|Refusal As {@see createOrder()}.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When its answer is past the size limit, or not of its documented shape.
     */
    public function createPaymentToken(PayPalSettings $settings, PaymentTokenRequest $token, string $requestId): PayPalResponse|Refusal
    {
        return $this->call($settings, 'POST /v3/vault/payment-tokens', 'createPaymentToken', ['body' => $token, 'paypalRequestId' => $requestId]);
    }

    /**
     * Read a saved payment method.
     *
     * @param  PayPalSettings  $settings  The settings, which {@see PayPalSettings::callRefusal()} passed.
     * @param  string  $id  The vault's id for it.
     * @return PayPalResponse|Refusal As {@see createOrder()}.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When its answer is past the size limit, or not of its documented shape.
     */
    public function getPaymentToken(PayPalSettings $settings, #[\SensitiveParameter] string $id): PayPalResponse|Refusal
    {
        return $this->call($settings, 'GET /v3/vault/payment-tokens/{id}', 'getPaymentToken', ['id' => $id]);
    }

    /**
     * Delete a saved payment method.
     *
     * @param  PayPalSettings  $settings  The settings, which {@see PayPalSettings::callRefusal()} passed.
     * @param  string  $id  The vault's id for it.
     * @return PayPalResponse|Refusal As {@see createOrder()}.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When its answer is past the size limit, or not of its documented shape.
     */
    public function deletePaymentToken(PayPalSettings $settings, #[\SensitiveParameter] string $id): PayPalResponse|Refusal
    {
        return $this->call($settings, 'DELETE /v3/vault/payment-tokens/{id}', 'deletePaymentToken', ['id' => $id]);
    }

    /**
     * Send a legacy notification back to PayPal exactly as it came, after `cmd=_notify-validate&`, and
     * read PayPal's word on it.
     *
     * @param  string  $address  The confirmation address of the environment set.
     * @param  string  $body  The notification's body, byte for byte.
     * @return array{status: int, word: string} The status and the start of the answer's text, trimmed.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     */
    public function confirmLegacy(string $address, #[\SensitiveParameter] string $body): array
    {
        $sent = 'cmd=_notify-validate&'.$body;
        $response = $this->send('the confirmation of a legacy notification', static fn (PendingRequest $request): Response => $request
            ->withUserAgent(self::USER_AGENT)
            ->withBody($sent, 'application/x-www-form-urlencoded')
            ->post($address));

        return ['status' => $response->status(), 'word' => trim(substr($response->body(), 0, 100))];
    }

    /**
     * Fetch a signing certificate.
     *
     * @param  string  $address  Its address, on the certificate host of the environment set.
     * @return array{status: int, body: string} The status and the body.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     */
    public function certificate(string $address): array
    {
        $response = $this->send('a signing certificate', static fn (PendingRequest $request): Response => $request->get($address));

        return ['status' => $response->status(), 'body' => $response->body()];
    }

    /**
     * Call one of the library's controllers, and read its answer or its exception.
     *
     * @param  PayPalSettings  $settings  The settings, which {@see PayPalSettings::callRefusal()} passed.
     * @param  string  $what  What it is, for a refusal or a fault, with no id in it.
     * @param  string  $method  The controller's method.
     * @param  array<string, mixed>  $options  Its options.
     * @return PayPalResponse|Refusal The answer whatever its status; a refusal with code `unavailable` when no
     *                                token could be got, so nothing else was sent.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When its answer is past the size limit, or not of its documented shape.
     */
    private function call(PayPalSettings $settings, string $what, string $method, array $options): PayPalResponse|Refusal
    {
        try {
            $answer = $this->library !== null ? ($this->library)($method, $options) : $this->viaLibrary($settings, $method, $options);
        } catch (AuthValidationException) {
            // Raised before the call is sent, when the library got no access token: PayPal refused the
            // credentials, failed, or could not be reached, which the library does not tell apart.
            return new Refusal(RefusalCode::Unavailable, 'PayPal gave no access token for the app\'s client id and secret, so nothing was sent. Check them on the plugin\'s settings, and that they are for the environment set, or try again later.', 'The payment company did not give the plugin an access token.');
        } catch (ApiException $failed) {
            $response = $failed->getHttpResponse();
            if ($response === null) {
                throw new PluginTimedOut("PayPal could not be reached in time for {$what}.");
            }

            return self::answerOf($response->getStatusCode(), (string) $response->getRawBody(), $what);
        } catch (JsonMapperException) {
            throw new PluginFailure("PayPal's answer to {$what} is not of the shape its documentation gives.");
        }
        if (! $answer instanceof ApiResponse) {
            throw new \LogicException('The library answers a call with its own answer.');
        }
        $body = $answer->getBody();

        return self::answerOf((int) $answer->getStatusCode(), is_string($body) ? $body : '', $what);
    }

    /**
     * An access token for a call the library does not cover, asked for with the app's credentials through
     * the library; a refusal when PayPal gave none, and then nothing else is sent. It is kept in this
     * object, as the library keeps its own, and used again for as long as this object lives, so a reading
     * of many pages asks for one, until {@see TOKEN_MARGIN_SECONDS} before PayPal says it runs out, or
     * until the environment or the credentials change. A caller never logs or keeps it.
     *
     * @param  PayPalSettings  $settings  The settings, which {@see PayPalSettings::callRefusal()} passed.
     * @param  bool  $fresh  Whether a new one is asked for whatever is kept, as after PayPal answered 401 to the one kept.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When its answer is past the size limit.
     */
    public function accessToken(PayPalSettings $settings, bool $fresh = false): string|Refusal
    {
        $for = hash('sha256', $settings->environment."\n".$settings->clientId."\n".$settings->clientSecret);
        $now = $this->clock->now();
        if (! $fresh && $this->token !== null && $this->tokenFor !== null && hash_equals($this->tokenFor, $for) && $this->tokenUntil !== null && $now < $this->tokenUntil) {
            return $this->token;
        }
        $this->token = null;
        $basic = 'Basic '.base64_encode($settings->clientId.':'.$settings->clientSecret);
        $answer = $this->call($settings, 'the access token', 'requestToken', ['authorization' => $basic]);
        $token = $answer instanceof PayPalResponse && $answer->succeeded() ? ($answer->body['access_token'] ?? null) : null;
        if (! is_string($token) || preg_match('/^[\x21-\x7E]{10,4000}$/', $token) !== 1) {
            return $answer instanceof Refusal ? $answer : new Refusal(RefusalCode::Unavailable, 'PayPal gave no access token for the app\'s client id and secret, so nothing was sent. Check them on the plugin\'s settings, or try again later.', 'The payment company did not give the plugin an access token.');
        }
        $seconds = $answer->body['expires_in'] ?? null;
        if (is_int($seconds) && $seconds > self::TOKEN_MARGIN_SECONDS) {
            // One PayPal does not say lasts past the margin is used for this call alone.
            $this->token = $token;
            $this->tokenFor = $for;
            $this->tokenUntil = $now->modify('+'.($seconds - self::TOKEN_MARGIN_SECONDS).' seconds');
        }

        return $token;
    }

    /**
     * Call the library's controller.
     *
     * @param  PayPalSettings  $settings  The settings.
     * @param  string  $method  The controller's method.
     * @param  array<string, mixed>  $options  Its options.
     *
     * @throws ApiException When the call got no answer.
     * @throws AuthValidationException When PayPal gave no access token.
     * @throws JsonMapperException When the answer is not of its documented shape.
     */
    private function viaLibrary(PayPalSettings $settings, string $method, array $options): ApiResponse
    {
        $client = $this->client($settings);
        $id = is_string($options['id'] ?? null) ? $options['id'] : '';

        return match ($method) {
            'requestToken' => $client->getOAuthAuthorizationController()->requestToken($options),
            'createOrder' => $client->getOrdersController()->createOrder($options),
            'getOrder' => $client->getOrdersController()->getOrder($options),
            'captureOrder' => $client->getOrdersController()->captureOrder($options),
            'refundCapturedPayment' => $client->getPaymentsController()->refundCapturedPayment($options),
            'getCapturedPayment' => $client->getPaymentsController()->getCapturedPayment($options),
            'getRefund' => $client->getPaymentsController()->getRefund($options),
            'createSetupToken' => $client->getVaultController()->createSetupToken($options),
            'getSetupToken' => $client->getVaultController()->getSetupToken($id),
            'createPaymentToken' => $client->getVaultController()->createPaymentToken($options),
            'getPaymentToken' => $client->getVaultController()->getPaymentToken($id),
            'deletePaymentToken' => $client->getVaultController()->deletePaymentToken($id),
            default => throw new \LogicException("The plugin calls no method {$method} of the library."),
        };
    }

    /**
     * The library's client for the settings: the one made before while the environment and the credentials
     * are the same, so its access token is used again. Making it sends nothing: the library gets its first
     * token at its first call.
     *
     * @param  PayPalSettings  $settings  The settings, which {@see PayPalSettings::callRefusal()} passed.
     */
    public function client(PayPalSettings $settings): PaypalServerSdkClient
    {
        $for = hash('sha256', $settings->environment."\n".$settings->clientId."\n".$settings->clientSecret);
        if ($this->client !== null && $this->clientFor !== null && hash_equals($this->clientFor, $for)) {
            return $this->client;
        }
        $credentials = ClientCredentialsAuthCredentialsBuilder::init((string) $settings->clientId, (string) $settings->clientSecret)
            ->oAuthClockSkew(self::TOKEN_MARGIN_SECONDS);
        $this->client = PaypalServerSdkClientBuilder::init()
            ->environment($settings->sandbox() ? Environment::SANDBOX : Environment::PRODUCTION)
            ->clientCredentialsAuthCredentials($credentials)
            ->timeout(self::TIMEOUT_SECONDS)
            ->enableRetries(false)
            ->numberOfRetries(0)
            ->build();
        $this->clientFor = $for;

        return $this->client;
    }

    /**
     * An answer as JSON: its status and its decoded body, empty for none, and kept as not understood when
     * the body is not JSON.
     *
     * @param  int  $status  The HTTP status.
     * @param  string  $body  The body, as it came.
     * @param  string  $what  What was asked, for the fault.
     *
     * @throws PluginFailure When the body is larger than the plugin takes.
     */
    private static function answerOf(int $status, string $body, string $what): PayPalResponse
    {
        if (strlen($body) > self::MAXIMUM_BYTES) {
            throw new PluginFailure("PayPal's answer to {$what} was larger than the plugin takes.");
        }
        if (trim($body) === '') {
            return new PayPalResponse($status, []);
        }
        try {
            $decoded = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $decoded = null;
        }

        return is_array($decoded) ? new PayPalResponse($status, $decoded) : new PayPalResponse($status, [], false);
    }

    /**
     * Make one request by Laravel's client, with the care every call out takes.
     *
     * @param  string  $what  What it is, for a fault.
     * @param  \Closure(PendingRequest): Response  $request  Makes the request.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     */
    private function send(string $what, \Closure $request): Response
    {
        $tooLarge = new \ArrayObject;
        try {
            return $request($this->http->withOptions($this->options($tooLarge)));
        } catch (HttpClientException|GuzzleException) {
            // The library hands back every failed transfer, the size guard's among them, as its own exception.
            throw count($tooLarge) > 0 ? new PluginFailure("PayPal's answer to {$what} was larger than the plugin takes.") : new PluginTimedOut("PayPal could not be reached in time for {$what}.");
        }
    }

    /**
     * The client's options: the certificate verified, no redirect, HTTPS only, and the two limits.
     *
     * @param  \ArrayObject<int, true>  $tooLarge  Gains an entry when the answer passes the size limit.
     * @return array<string, mixed>
     */
    private function options(\ArrayObject $tooLarge): array
    {
        $guard = static function (int|float $expected, int|float $received) use ($tooLarge): void {
            if ($expected > self::MAXIMUM_BYTES || $received > self::MAXIMUM_BYTES) {
                $tooLarge->append(true);

                throw new \RuntimeException('PayPal\'s answer was larger than the plugin takes.');
            }
        };

        return [
            'verify' => true,
            'allow_redirects' => false,
            'protocols' => ['https'],
            'timeout' => self::TIMEOUT_SECONDS,
            'connect_timeout' => self::TIMEOUT_SECONDS,
            'on_headers' => static function (ResponseInterface $response) use ($guard): void {
                $length = $response->getHeaderLine('Content-Length');
                $guard(is_numeric($length) ? (int) $length : 0, 0);
            },
            'progress' => static function (int|float $downloadTotal, int|float $downloaded) use ($guard): void {
                $guard($downloadTotal, $downloaded);
            },
        ];
    }
}
