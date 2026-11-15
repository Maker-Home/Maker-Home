<?php

declare(strict_types=1);

namespace Plugins\Twilio;

use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\PluginTimedOut;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\Response;
use Psr\Http\Message\ResponseInterface;

/**
 * Twilio's REST API, as its reference documents it, and only the two calls this plugin makes: creating a
 * message, `POST https://api.twilio.com/2010-04-01/Accounts/{AccountSid}/Messages.json`, a form; and
 * reading a Messaging Service, `GET https://messaging.twilio.com/v1/Services/{Sid}`. Each is made with the
 * API key's id and secret as basic authentication. Only those two fixed hosts are called, never one from
 * a setting, and an id is put in an address only once it is of its form.
 *
 * Every call verifies the certificate, follows no redirect, takes HTTPS alone, and gives up past a time
 * limit and a size limit. A call that cannot reach Twilio in time is a time-out fault, and one cut off past
 * the size limit is a fault. Any answer is handed back as its status and its body read as JSON, or none
 * where it is not JSON; what it means is the plugin's to say. The key's secret is never in a fault or the
 * log.
 */
final readonly class TwilioApi
{
    /** The address of the accounts of the REST API; an account's id and `/Messages.json` follow it. */
    public const string API_ADDRESS = 'https://api.twilio.com/2010-04-01/Accounts/';

    /** The address of the Messaging Services; a service's id follows it. */
    public const string MESSAGING_ADDRESS = 'https://messaging.twilio.com/v1/Services/';

    /** The most seconds one request may take, inside the registry's limit on one plugin call. */
    public const int TIMEOUT_SECONDS = 10;

    /** The largest answer taken. */
    public const int MAXIMUM_BYTES = 1_000_000;

    /**
     * The addresses and the authorities have defaults, so that the registry gives none: only a test, which
     * calls a listener of its own, names them.
     *
     * @param  Factory  $http  Laravel's HTTP client.
     * @param  string  $apiAddress  {@see API_ADDRESS} in use.
     * @param  string  $messagingAddress  {@see MESSAGING_ADDRESS} in use.
     * @param  ?string  $authorities  The file of the authorities a certificate is verified against; null for
     *                                the system's own. A certificate is verified either way.
     */
    public function __construct(
        private Factory $http,
        private string $apiAddress = self::API_ADDRESS,
        private string $messagingAddress = self::MESSAGING_ADDRESS,
        private ?string $authorities = null,
    ) {}

    /**
     * Create a message.
     *
     * @param  string  $accountSid  The account's id, of its form.
     * @param  array<string, string>  $fields  The form's fields.
     * @param  string  $keySid  The API key's id.
     * @param  string  $keySecret  The API key's secret.
     * @return array{0: int, 1: ?array<array-key, mixed>} The answer's status, and its body where it is JSON.
     *
     * @throws PluginTimedOut When Twilio cannot be reached in time.
     * @throws PluginFailure When its answer is larger than the plugin takes.
     * @throws \LogicException When the account's id is not of its form.
     */
    public function createMessage(string $accountSid, #[\SensitiveParameter] array $fields, string $keySid, #[\SensitiveParameter] string $keySecret): array
    {
        if (preg_match(TwilioSettings::ACCOUNT_SID, $accountSid) !== 1) {
            throw new \LogicException('An account\'s id begins AC and has 32 hexadecimal characters.');
        }

        return $this->answerOf($this->send('creating a message', fn (array $options): Response => $this->http->withOptions($options)->withBasicAuth($keySid, $keySecret)->acceptJson()->asForm()->post($this->apiAddress.$accountSid.'/Messages.json', $fields)));
    }

    /**
     * Read a Messaging Service.
     *
     * @param  string  $serviceSid  The service's id, of its form.
     * @param  string  $keySid  The API key's id.
     * @param  string  $keySecret  The API key's secret.
     * @return array{0: int, 1: ?array<array-key, mixed>} The answer's status, and its body where it is JSON.
     *
     * @throws PluginTimedOut When Twilio cannot be reached in time.
     * @throws PluginFailure When its answer is larger than the plugin takes.
     * @throws \LogicException When the service's id is not of its form.
     */
    public function readService(string $serviceSid, string $keySid, #[\SensitiveParameter] string $keySecret): array
    {
        if (preg_match(TwilioSettings::SERVICE_SID, $serviceSid) !== 1) {
            throw new \LogicException('A Messaging Service\'s id begins MG and has 32 hexadecimal characters.');
        }

        return $this->answerOf($this->send('reading the Messaging Service', fn (array $options): Response => $this->http->withOptions($options)->withBasicAuth($keySid, $keySecret)->acceptJson()->get($this->messagingAddress.$serviceSid)));
    }

    /**
     * Make one request, with the care every call out takes.
     *
     * @param  string  $what  What the call is, for a fault's message.
     * @param  \Closure(array<string, mixed>): Response  $request  Makes the request with the options given.
     *
     * @throws PluginTimedOut When Twilio cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     */
    private function send(string $what, \Closure $request): Response
    {
        $tooLarge = new \ArrayObject;
        try {
            return $request($this->options($tooLarge));
        } catch (HttpClientException|GuzzleException) {
            // The library hands back every failed transfer, the size guard's among them, as its own exception.
            throw count($tooLarge) > 0 ? new PluginFailure("Twilio's answer to {$what} was larger than the plugin takes.") : new PluginTimedOut("Twilio could not be reached in time for {$what}.");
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

                throw new \RuntimeException('Twilio\'s answer was larger than the plugin takes.');
            }
        };

        return [
            'verify' => $this->authorities ?? true,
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

    /**
     * An answer's status, and its body where it is a JSON object within the size limit.
     *
     * @param  Response  $response  The answer.
     * @return array{0: int, 1: ?array<array-key, mixed>}
     */
    private function answerOf(Response $response): array
    {
        $body = $response->body();
        if (strlen($body) > self::MAXIMUM_BYTES) {
            return [$response->status(), null];
        }
        $decoded = json_decode($body, true, 32);

        return [$response->status(), is_array($decoded) ? $decoded : null];
    }
}
