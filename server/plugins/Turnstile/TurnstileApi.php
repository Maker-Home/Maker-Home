<?php

declare(strict_types=1);

namespace Plugins\Turnstile;

use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\PluginTimedOut;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\Response;
use Psr\Http\Message\ResponseInterface;

/**
 * Cloudflare Turnstile's one call the plugin makes, as Cloudflare's page on server-side validation
 * documents it: `POST https://challenges.cloudflare.com/turnstile/v0/siteverify`, a form of `secret`,
 * `response` and, where given, `remoteip` and `idempotency_key`, answered with JSON. Only that fixed
 * address is called, never one from a setting.
 *
 * The call verifies the certificate, follows no redirect, takes HTTPS alone, and gives up past a short
 * time limit and a size limit. A call that cannot reach Cloudflare in time is a time-out fault, and one cut
 * off past the size limit is a fault. Any answer is handed back as its status and its body read as JSON,
 * or none where it is not JSON; what it means is the plugin's to say. The secret and the token are never in
 * a fault or the log.
 */
final readonly class TurnstileApi
{
    /** The address answers are checked at. */
    public const string VERIFY_ADDRESS = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    /** The most seconds the call may take: a person waits on it before their payment starts. */
    public const int TIMEOUT_SECONDS = 5;

    /** The largest answer taken. */
    public const int MAXIMUM_BYTES = 100_000;

    /**
     * The address and the authorities have defaults, so that the registry gives none: only a test, which
     * calls a listener of its own, names them.
     *
     * @param  Factory  $http  Laravel's HTTP client.
     * @param  string  $verifyAddress  {@see VERIFY_ADDRESS} in use.
     * @param  ?string  $authorities  The file of the authorities a certificate is verified against; null for
     *                                the system's own. A certificate is verified either way.
     */
    public function __construct(
        private Factory $http,
        private string $verifyAddress = self::VERIFY_ADDRESS,
        private ?string $authorities = null,
    ) {}

    /**
     * Check one answer.
     *
     * @param  array<string, string>  $fields  The form's fields: the secret, the token, and the caller's
     *                                         address and the idempotency key where given.
     * @return array{0: int, 1: ?array<array-key, mixed>} The answer's status, and its body where it is JSON.
     *
     * @throws PluginTimedOut When Cloudflare cannot be reached in time.
     * @throws PluginFailure When its answer is larger than the plugin takes.
     */
    public function verify(#[\SensitiveParameter] array $fields): array
    {
        $tooLarge = new \ArrayObject;
        try {
            $response = $this->http->withOptions($this->options($tooLarge))->acceptJson()->asForm()->post($this->verifyAddress, $fields);
        } catch (HttpClientException|GuzzleException) {
            // The library hands back every failed transfer, the size guard's among them, as its own exception.
            throw count($tooLarge) > 0 ? new PluginFailure('Cloudflare\'s answer to checking an answer was larger than the plugin takes.') : new PluginTimedOut('Cloudflare could not be reached in time to check an answer.');
        }

        return self::answerOf($response);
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

                throw new \RuntimeException('Cloudflare\'s answer was larger than the plugin takes.');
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
    private static function answerOf(Response $response): array
    {
        $body = $response->body();
        if (strlen($body) > self::MAXIMUM_BYTES) {
            return [$response->status(), null];
        }
        $decoded = json_decode($body, true, 32);

        return [$response->status(), is_array($decoded) ? $decoded : null];
    }
}
