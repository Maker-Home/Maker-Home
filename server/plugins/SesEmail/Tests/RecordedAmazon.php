<?php

declare(strict_types=1);

namespace Plugins\SesEmail\Tests;

use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * Amazon's two services as their API references document them, at the HTTP handler of Amazon's own kit,
 * so every request the kit makes is kept as it would go on the wire and answered with a recorded shape.
 *
 * It answers SES's SendEmail (`POST /v2/email/outbound-emails`, answering a `MessageId`) and GetAccount
 * (`GET /v2/email/account`), and SNS's ConfirmSubscription (a form `POST /` answered in XML), which
 * confirms only a token it issued. A refusal is answered as Amazon answers it, with its status and its
 * error code, and handed back as the kit's own handler hands back an HTTP error. Nothing leaves the
 * process.
 */
final class RecordedAmazon
{
    /** The token SNS issued for the topic. */
    public const string ISSUED_TOKEN = '2336412f37fb687f5d51e6e2425f004aed9c3d9d16bd1b4bdd8f0b8e0e7a2c5b';

    /** @var list<RequestInterface> Every request, in order. */
    public array $requests = [];

    /** @var ?array{0: int, 1: string} The status and error code SendEmail answers in place of an id; null while it takes messages. */
    public ?array $sendRefusal = null;

    /** Whether every request fails to connect. */
    public bool $unreachable = false;

    /** @var list<bool> How each of the next requests fails, in order: true it fails to connect, false it is answered 503. */
    public array $failsNext = [];

    /** How many messages SES took. */
    private int $taken = 0;

    /**
     * The handler, as the kit's `http_handler` option takes it.
     */
    public function handler(): \Closure
    {
        return fn (RequestInterface $request, array $options): PromiseInterface => $this->respond($request);
    }

    /**
     * The requests made to one path, in order.
     *
     * @param  string  $method  The method.
     * @param  string  $path  The path.
     * @return list<RequestInterface>
     */
    public function requestsTo(string $method, string $path): array
    {
        return array_values(array_filter($this->requests, static fn (RequestInterface $request): bool => $request->getMethod() === $method && $request->getUri()->getPath() === $path));
    }

    /**
     * The decoded body of every SendEmail, with the raw message decoded.
     *
     * @return list<array{request: array<string, mixed>, raw: string}>
     */
    public function sends(): array
    {
        $sends = [];
        foreach ($this->requestsTo('POST', '/v2/email/outbound-emails') as $request) {
            $body = json_decode((string) $request->getBody(), true);
            $raw = is_array($body) && is_string($body['Content']['Raw']['Data'] ?? null) ? (string) base64_decode($body['Content']['Raw']['Data'], true) : '';
            $sends[] = ['request' => is_array($body) ? $body : [], 'raw' => $raw];
        }

        return $sends;
    }

    /**
     * Answer one request as the service would.
     *
     * @param  RequestInterface  $request  The request.
     */
    private function respond(RequestInterface $request): PromiseInterface
    {
        $this->requests[] = $request;
        $failsNext = array_shift($this->failsNext);
        if ($this->unreachable || $failsNext === true) {
            return Create::rejectionFor(['exception' => new ConnectException('Could not resolve host', $request), 'connection_error' => true, 'response' => null]);
        }
        if ($failsNext === false) {
            return $this->refused($request, 503, ['Content-Type' => 'text/xml'], '<ErrorResponse xmlns="http://sns.amazonaws.com/doc/2010-03-31/"><Error><Type>Receiver</Type><Code>ServiceUnavailable</Code><Message>Service is unavailable</Message></Error><RequestId>9f3c</RequestId></ErrorResponse>');
        }
        $path = $request->getUri()->getPath();
        if ($request->getMethod() === 'POST' && $path === '/v2/email/outbound-emails') {
            if ($this->sendRefusal !== null) {
                return $this->refused($request, $this->sendRefusal[0], ['Content-Type' => 'application/json', 'x-amzn-ErrorType' => $this->sendRefusal[1]], (string) json_encode(['message' => 'Email address is not verified. The following identities failed the check in region US-EAST-1: someone@example.org']));
            }
            $this->taken++;

            return Create::promiseFor(new Response(200, ['Content-Type' => 'application/json', 'x-amzn-RequestId' => 'b5ad0bb9'], (string) json_encode(['MessageId' => sprintf('0100018f%08d-1a2b3c4d-5e6f-4a5b-8c9d-0e1f2a3b4c5d-000000', $this->taken)])));
        }
        if ($request->getMethod() === 'GET' && $path === '/v2/email/account') {
            return Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
                'DedicatedIpAutoWarmupEnabled' => false,
                'EnforcementStatus' => 'HEALTHY',
                'ProductionAccessEnabled' => true,
                'SendQuota' => ['Max24HourSend' => 50000.0, 'MaxSendRate' => 14.0, 'SentLast24Hours' => 12.0],
                'SendingEnabled' => true,
                'SuppressionAttributes' => ['SuppressedReasons' => ['BOUNCE', 'COMPLAINT']],
            ])));
        }
        if ($request->getMethod() === 'POST' && $request->getUri()->getHost() === 'sns.us-east-1.amazonaws.com' && $path === '/') {
            parse_str((string) $request->getBody(), $form);
            $topic = $form['TopicArn'] ?? null;
            if (($form['Action'] ?? null) !== 'ConfirmSubscription' || ($form['Token'] ?? null) !== self::ISSUED_TOKEN || ! is_string($topic)) {
                return $this->refused($request, 400, ['Content-Type' => 'text/xml'], '<ErrorResponse xmlns="http://sns.amazonaws.com/doc/2010-03-31/"><Error><Type>Sender</Type><Code>InvalidParameter</Code><Message>Invalid parameter: Token</Message></Error><RequestId>9f3b</RequestId></ErrorResponse>');
            }

            return Create::promiseFor(new Response(200, ['Content-Type' => 'text/xml'], '<ConfirmSubscriptionResponse xmlns="http://sns.amazonaws.com/doc/2010-03-31/"><ConfirmSubscriptionResult><SubscriptionArn>'.$topic.':80289ba6-0fd4-4079-afb4-ce8c8260f0ca</SubscriptionArn></ConfirmSubscriptionResult><ResponseMetadata><RequestId>b9275252-3774-11df-9540-99d0768312d3</RequestId></ResponseMetadata></ConfirmSubscriptionResponse>'));
        }

        return $this->refused($request, 404, ['Content-Type' => 'application/json', 'x-amzn-ErrorType' => 'NotFoundException'], '{"message":"Not found"}');
    }

    /**
     * An HTTP error, handed back as the kit's own handler hands one back.
     *
     * @param  RequestInterface  $request  The request.
     * @param  int  $status  The status.
     * @param  array<string, string>  $headers  The headers.
     * @param  string  $body  The body.
     */
    private function refused(RequestInterface $request, int $status, array $headers, string $body): PromiseInterface
    {
        $response = new Response($status, $headers, $body);

        return Create::rejectionFor(['exception' => $status >= 500 ? new ServerException('The service failed.', $request, $response) : new ClientException('The service refused the request.', $request, $response), 'connection_error' => false, 'response' => $response]);
    }
}
