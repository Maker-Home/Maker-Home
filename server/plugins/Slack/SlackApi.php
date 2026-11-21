<?php

declare(strict_types=1);

namespace Plugins\Slack;

use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\Response;
use Psr\Http\Message\ResponseInterface;

/**
 * Slack's Web API, as the vendor documents it, and only the methods this plugin uses: each method is
 * `https://slack.com/api/<method>`, called by POST with the bot token as a bearer token, its arguments as
 * JSON in UTF-8, which is said in the body's type, for a method that writes and as a form for one that
 * reads; every answer is HTTP 200 with a JSON
 * body whose `ok` says whether the method did it, and whose `error` names why not; an app over a
 * method's rate limit is answered 429 with `Retry-After`. Only that one fixed address is called, never one
 * from a setting.
 *
 * Every call verifies the certificate, follows no redirect, takes HTTPS alone, and gives up past a time
 * limit and a size limit, as options Laravel's HTTP client and its library take. A call that cannot reach
 * Slack in time, or is cut off past the size limit, is a time-out fault. An answer over the
 * rate limit, of another status, or that is not what the documentation gives, is a refusal with code
 * `unavailable` that says which and carries nothing of the answer's body. A token is never in a refusal,
 * a fault or the log.
 */
final readonly class SlackApi
{
    /** The Web API's address; a method's name follows it. */
    public const string ADDRESS = 'https://slack.com/api/';

    /** The type of a body of JSON: Slack warns of one that does not name its character set. */
    public const string JSON = 'application/json; charset=utf-8';

    /** The most seconds one request may take, inside the registry's limit on one plugin call. */
    public const int TIMEOUT_SECONDS = 10;

    /** The largest answer taken. */
    public const int MAXIMUM_BYTES = 1_000_000;

    /** What a method's name looks like, such as chat.postMessage. */
    private const string METHOD = '/^[a-z]+(\.[A-Za-z]+)+$/';

    /**
     * The address and the authorities have defaults, so that the registry gives neither: only a test, which
     * calls a listener of its own, names them.
     *
     * @param  Factory  $http  Laravel's HTTP client.
     * @param  string  $address  The Web API's address; {@see ADDRESS} in use.
     * @param  ?string  $authorities  The file of the authorities a certificate is verified against; null for
     *                                the system's own. A certificate is verified either way.
     */
    public function __construct(
        private Factory $http,
        private string $address = self::ADDRESS,
        private ?string $authorities = null,
    ) {}

    /**
     * Call a method that writes, with its arguments as JSON.
     *
     * @param  string  $method  The method's name, such as chat.postMessage.
     * @param  array<string, string|int|bool|list<array<string, mixed>>>  $arguments  Its arguments; a list is one of objects, such as `blocks`.
     * @param  string  $token  The bot token.
     * @return array<array-key, mixed>|Refusal The answer's body, whatever `ok` says; a refusal with code `unavailable`.
     *
     * @throws PluginTimedOut When Slack cannot be reached in time.
     */
    public function write(string $method, array $arguments, #[\SensitiveParameter] string $token): array|Refusal
    {
        return $this->answerOf($this->send($method, $token, static fn (Factory $http, string $address, array $options): Response => $http->withOptions($options)->withToken($token)->acceptJson()->asJson()->contentType(self::JSON)->post($address, $arguments)), $method);
    }

    /**
     * Call a method that reads, with its arguments as a form.
     *
     * @param  string  $method  The method's name, such as users.lookupByEmail.
     * @param  array<string, string>  $arguments  Its arguments.
     * @param  string  $token  The bot token.
     * @param  ?float  $seconds  The most seconds it may take, where less than {@see TIMEOUT_SECONDS} is left of a call; null for that.
     * @return array<array-key, mixed>|Refusal The answer's body, whatever `ok` says; a refusal with code `unavailable`.
     *
     * @throws PluginTimedOut When Slack cannot be reached in time.
     */
    public function read(string $method, array $arguments, #[\SensitiveParameter] string $token, ?float $seconds = null): array|Refusal
    {
        return $this->answerOf($this->send($method, $token, static fn (Factory $http, string $address, array $options): Response => $http->withOptions($options)->withToken($token)->acceptJson()->asForm()->post($address, $arguments), $seconds), $method);
    }

    /**
     * Why a method did not do it, as Slack names it in `error`, which carries nothing of the call.
     *
     * @param  array<array-key, mixed>  $answer  The answer's body.
     */
    public static function errorOf(array $answer): string
    {
        $error = $answer['error'] ?? null;

        return is_string($error) && preg_match('/^[a-z0-9_.]{1,100}$/', $error) === 1 ? $error : 'an error with no name';
    }

    /**
     * Make one request, with the care every call out takes.
     *
     * @param  string  $method  The method's name.
     * @param  string  $token  The bot token, which only the request carries.
     * @param  \Closure(Factory, string, array<string, mixed>): Response  $request  Makes the request.
     * @param  ?float  $seconds  The most seconds it may take; null for {@see TIMEOUT_SECONDS}.
     *
     * @throws PluginTimedOut When Slack cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     * @throws \LogicException When the method's name is not one.
     */
    private function send(string $method, #[\SensitiveParameter] string $token, \Closure $request, ?float $seconds = null): Response
    {
        if (preg_match(self::METHOD, $method) !== 1) {
            throw new \LogicException('A method of Slack\'s Web API has a name such as chat.postMessage.');
        }
        $tooLarge = new \ArrayObject;
        try {
            return $request($this->http, $this->address.$method, $this->options($tooLarge, min(self::TIMEOUT_SECONDS, $seconds ?? self::TIMEOUT_SECONDS)));
        } catch (HttpClientException|GuzzleException) {
            // The library hands back every failed transfer, the size guard's among them, as its own exception.
            throw count($tooLarge) > 0 ? new PluginFailure("Slack's answer to {$method} was larger than the plugin takes.") : new PluginTimedOut("Slack's {$method} could not be reached in time.");
        }
    }

    /**
     * The client's options: the certificate verified, no redirect, HTTPS only, and the two limits.
     *
     * @param  \ArrayObject<int, true>  $tooLarge  Gains an entry when the answer passes the size limit.
     * @param  int|float  $seconds  The most seconds the request may take, to connect and in all.
     * @return array<string, mixed>
     */
    private function options(\ArrayObject $tooLarge, int|float $seconds): array
    {
        $guard = static function (int|float $expected, int|float $received) use ($tooLarge): void {
            if ($expected > self::MAXIMUM_BYTES || $received > self::MAXIMUM_BYTES) {
                $tooLarge->append(true);

                throw new \RuntimeException('Slack\'s answer was larger than the plugin takes.');
            }
        };

        return [
            'verify' => $this->authorities ?? true,
            'allow_redirects' => false,
            'protocols' => ['https'],
            'timeout' => $seconds,
            'connect_timeout' => $seconds,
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
     * The body of an answer, when it is a whole answer of JSON within the size limit.
     *
     * @param  Response  $response  The answer.
     * @param  string  $method  The method, for the message.
     * @return array<array-key, mixed>|Refusal
     */
    private function answerOf(Response $response, string $method): array|Refusal
    {
        $status = $response->status();
        if ($status === 429) {
            $wait = $response->header('Retry-After');

            return self::refused("Slack's {$method} is over its rate limit".(ctype_digit($wait) ? " for {$wait} seconds" : '').'.');
        }
        if ($status !== 200) {
            return self::refused("Slack answered {$method} with status {$status}.");
        }
        $body = $response->body();
        if (strlen($body) > self::MAXIMUM_BYTES) {
            return self::refused("Slack's answer to {$method} was larger than the plugin takes.");
        }
        try {
            $decoded = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return self::refused("Slack's answer to {$method} is not JSON.");
        }

        return is_array($decoded) && is_bool($decoded['ok'] ?? null) ? $decoded : self::refused("Slack's answer to {$method} is not what its documentation gives.");
    }

    /**
     * A refusal of Slack's.
     *
     * @param  string  $why  What happened, for an admin; nothing of the answer's body.
     */
    private static function refused(string $why): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, $why, 'The message transport\'s outside system did not answer as its documentation gives.');
    }
}
