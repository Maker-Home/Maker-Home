<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Hooks\HostResolver;
use App\Contracts\OwnServiceHttp;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\HttpMethod;
use App\Services\Hooks\CheckedOutboundHttp;
use App\Support\Integrations\OwnServiceResponse;
use App\Support\Refusal;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\HttpClientException;
use Psr\Http\Message\ResponseInterface;

/**
 * Calls a service of the system's own over Laravel's HTTP client, with the checks of {@see OwnServiceHttp}
 * at every call (docs/design.md SEC-65). The services are the hosts the environment names (the search
 * engine's host and port, from `MH_SEARCH_HOSTNAME` and `MH_SEARCH_PORT`, read in `config/app.php` and
 * handed here), each a host name in lower case, with a port after a colon where only that port is the
 * service's.
 *
 * The host of an address must be one of them by name. It is resolved now, every address it resolves to
 * must be one no global address is, and the call goes to the first of them and to no other, pinned in the
 * client, so a name pointed elsewhere between the check and the call is not followed. A redirect is never
 * followed: it is refused. The certificate of an https address is verified, and nothing here turns that
 * off. Connecting is held to {@see CONNECT_SECONDS}, well under any call's limit: a service of the
 * system's own is on the host's own network, where a connection is made in milliseconds, so one that
 * takes longer is a service that is not there, and the caller is told at once.
 */
final readonly class CheckedOwnServiceHttp implements OwnServiceHttp
{
    /** The seconds connecting may take, whatever the call's own limit. */
    public const float CONNECT_SECONDS = 0.5;

    /** @var list<array{host: string, port: ?int}> The services, as the environment names them. */
    private array $services;

    /**
     * @param  Factory  $http  Laravel's HTTP client.
     * @param  HostResolver  $resolver  Resolves a host name now.
     * @param  list<string>  $ownServices  The services the environment names: `host` or `host:port`.
     */
    public function __construct(
        private Factory $http,
        private HostResolver $resolver,
        array $ownServices,
    ) {
        $services = [];
        foreach ($ownServices as $entry) {
            $entry = strtolower(trim($entry));
            if (preg_match('/^([a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?)(?::([0-9]{1,5}))?\z/', $entry, $parts) !== 1) {
                continue;
            }
            $services[] = ['host' => $parts[1], 'port' => isset($parts[3]) ? (int) $parts[3] : null];
        }
        $this->services = $services;
    }

    /**
     * Whether an address may be called now.
     *
     * @param  string  $address  The address.
     * @return true|Refusal A refusal with code `addressRefused`.
     */
    #[\Override]
    public function check(string $address): true|Refusal
    {
        $target = $this->target($address);

        return $target instanceof Refusal ? $target : true;
    }

    /**
     * Make one call to an address that passes the checks, pinned to the address checked.
     *
     * @param  HttpMethod  $method  The method.
     * @param  string  $address  The address.
     * @param  array<string, string>  $headers  The headers.
     * @param  ?string  $body  The body; null for none.
     * @param  int  $timeoutSeconds  The time limit, from 1.
     * @return OwnServiceResponse|Refusal A refusal with code `addressRefused`.
     */
    #[\Override]
    public function send(HttpMethod $method, string $address, array $headers = [], ?string $body = null, int $timeoutSeconds = 10): OwnServiceResponse|Refusal
    {
        $target = $this->target($address);
        if ($target instanceof Refusal) {
            return $target;
        }
        $tooLarge = new \ArrayObject;
        $request = $this->http->withOptions($this->options($target, max(1, $timeoutSeconds), $tooLarge))->withHeaders($headers);
        if ($body !== null) {
            $request = $request->withBody($body, $headers['Content-Type'] ?? 'application/json');
        }
        try {
            $response = $request->send($method->value, $address);
        } catch (HttpClientException|GuzzleException) {
            // A call cut off, refused or not answered in time is an answer of its own and never an exception.
            return new OwnServiceResponse(null, count($tooLarge) > 0 ? 'tooLarge' : 'noAnswer');
        }
        if (count($tooLarge) > 0) {
            return new OwnServiceResponse($response->status(), 'tooLarge');
        }
        if ($response->status() >= 300 && $response->status() < 400) {
            return self::refused('The service answered with a redirect, which is not followed.');
        }

        return new OwnServiceResponse($response->status(), null, $response->body());
    }

    /**
     * The client's options for one call to a checked address.
     *
     * @param  array{host: string, port: int, address: string, scheme: string}  $target  Where it goes.
     * @param  int  $timeoutSeconds  The time limit.
     * @param  \ArrayObject<int, true>  $tooLarge  Gains an entry when the answer passes the size limit.
     * @return array<string, mixed>
     */
    public function options(array $target, int $timeoutSeconds, \ArrayObject $tooLarge): array
    {
        $guard = static function (int|float $expected, int|float $received) use ($tooLarge): void {
            if ($expected > self::MAX_ANSWER_BYTES || $received > self::MAX_ANSWER_BYTES) {
                $tooLarge->append(true);

                throw new \RuntimeException('The answer is larger than the size limit.');
            }
        };
        $curl = [];
        if (filter_var($target['host'], FILTER_VALIDATE_IP) === false) {
            $curl[CURLOPT_RESOLVE] = [$target['host'].':'.$target['port'].':'.(str_contains($target['address'], ':') ? '['.$target['address'].']' : $target['address'])];
        }

        return [
            'verify' => true,
            'allow_redirects' => false,
            'protocols' => [$target['scheme']],
            'timeout' => $timeoutSeconds,
            'connect_timeout' => min((float) $timeoutSeconds, self::CONNECT_SECONDS),
            'curl' => $curl,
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
     * Where a call to an address goes, or why it may not.
     *
     * @param  string  $address  The address.
     * @return array{host: string, port: int, address: string, scheme: string}|Refusal A refusal with code `addressRefused`.
     */
    private function target(string $address): array|Refusal
    {
        $parts = parse_url($address);
        $scheme = strtolower(is_array($parts) ? ($parts['scheme'] ?? '') : '');
        if (! is_array($parts) || ! in_array($scheme, ['http', 'https'], true) || ($parts['host'] ?? '') === '') {
            return self::refused('The address is not an http or https address.');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return self::refused('The address carries a user or a password.');
        }
        $host = strtolower(trim($parts['host'], '[]'));
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        $named = false;
        foreach ($this->services as $service) {
            $named = $named || ($service['host'] === $host && ($service['port'] === null || $service['port'] === $port));
        }
        if (! $named) {
            return self::refused('The address\'s host, on that port, is not one the environment names as a service of the system\'s own.');
        }
        $resolved = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : $this->resolver->resolveAddresses($host);
        if ($resolved === []) {
            return self::refused('The address\'s host does not resolve.');
        }
        foreach ($resolved as $one) {
            if (inet_pton($one) === false || CheckedOutboundHttp::isGlobal($one)) {
                return self::refused('The address\'s host resolves to an address outside the system\'s own network.');
            }
        }

        return ['host' => $host, 'port' => $port, 'address' => $resolved[0], 'scheme' => $scheme];
    }

    /**
     * The refusal of an address.
     *
     * @param  string  $why  Why, for the developer.
     */
    private static function refused(string $why): Refusal
    {
        return new Refusal(RefusalCode::AddressRefused, 'The server may not call this address.', $why.' (SEC-65)', ['address' => $why]);
    }
}
