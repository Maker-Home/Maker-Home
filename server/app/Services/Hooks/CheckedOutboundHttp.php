<?php

declare(strict_types=1);

namespace App\Services\Hooks;

use App\Contracts\Hooks\HostResolver;
use App\Contracts\Hooks\OutboundHttp;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Hooks\OutboundHttpSettings;
use App\Support\Hooks\OutboundResponse;
use App\Support\Refusal;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Psr\Http\Message\ResponseInterface;

/**
 * Calls out over Laravel's HTTP client, with the checks of SEC-65 at every call (docs/design.md SEC-65).
 *
 * The address must be HTTPS and carry no user or password. Its host is resolved now (an address in the
 * URL is taken as it is), and every address it resolves to must be global: not private, loopback,
 * link-local, reserved, unspecified or multicast, unless the host is one the setting of private hosts
 * names. The call then goes to the first address checked and no other, pinned in the client, so a name
 * that resolves elsewhere between the check and the call is not followed; the certificate is verified for
 * the host, and no option of this class turns that off; HTTPS alone is spoken; no redirect is followed, so
 * one is answered as the status it is; and a call that takes longer than the time limit, or a body or an
 * answer larger than the size limit, is given up. A POST and a GET go the same way; only a GET's answer
 * carries its body.
 */
final readonly class CheckedOutboundHttp implements OutboundHttp
{
    /**
     * @param  Factory  $http  Laravel's HTTP client.
     * @param  HostResolver  $resolver  Resolves a host name now.
     * @param  SettingsReader  $settings  The time limit, the size limit and the private hosts.
     * @param  ?string  $authorities  The file of the certificate authorities a certificate is verified
     *                                against; null for the system's own. A certificate is verified either way.
     */
    public function __construct(
        private Factory $http,
        private HostResolver $resolver,
        private SettingsReader $settings,
        private ?string $authorities = null,
    ) {}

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
     * Send a body by POST to an address that passes the checks.
     *
     * @param  string  $address  The address.
     * @param  string  $body  The body.
     * @param  array<string, string>  $headers  The headers.
     * @return OutboundResponse|Refusal A refusal with code `addressRefused`.
     */
    #[\Override]
    public function post(string $address, string $body, array $headers): OutboundResponse|Refusal
    {
        if (strlen($body) > $this->settings->integer(OutboundHttpSettings::MAX_BYTES)) {
            $target = $this->target($address);

            return $target instanceof Refusal ? $target : new OutboundResponse(null, 'bodyTooLarge');
        }

        return $this->call($address, static fn (PendingRequest $request): Response => $request->withHeaders($headers)->withBody($body, $headers['Content-Type'] ?? 'application/json')->post($address), false);
    }

    /**
     * Fetch by GET from an address that passes the checks.
     *
     * @param  string  $address  The address.
     * @param  array<string, string>  $headers  The headers.
     * @return OutboundResponse|Refusal A refusal with code `addressRefused`.
     */
    #[\Override]
    public function get(string $address, array $headers = []): OutboundResponse|Refusal
    {
        return $this->call($address, static fn (PendingRequest $request): Response => $request->withHeaders($headers)->get($address), true);
    }

    /**
     * Make one call to an address that passes the checks, pinned to the address checked.
     *
     * @param  string  $address  The address.
     * @param  \Closure(PendingRequest): Response  $send  Sends the request.
     * @param  bool  $withBody  Whether the answer carries the body of a whole answer.
     * @return OutboundResponse|Refusal A refusal with code `addressRefused`.
     */
    private function call(string $address, \Closure $send, bool $withBody): OutboundResponse|Refusal
    {
        $target = $this->target($address);
        if ($target instanceof Refusal) {
            return $target;
        }
        $tooLarge = new \ArrayObject;
        try {
            $response = $send($this->http->withOptions($this->options($target['host'], $target['port'], $target['address'], $this->settings->integer(OutboundHttpSettings::TIMEOUT_SECONDS), $this->settings->integer(OutboundHttpSettings::MAX_BYTES), $tooLarge)));
        } catch (HttpClientException|GuzzleException) {
            // A transfer cut off, refused or not answered in time, an error answer cut off by the size guard
            // among them, is an answer of its own and never an exception (SEC-65).
            return new OutboundResponse(null, count($tooLarge) > 0 ? 'tooLarge' : 'noAnswer');
        }

        return count($tooLarge) > 0 ? new OutboundResponse($response->status(), 'tooLarge') : new OutboundResponse($response->status(), null, $withBody ? $response->body() : null);
    }

    /**
     * The client's options for one call to a checked address: the certificate verified, no redirect, the
     * address pinned to the one checked, HTTPS only, and the two limits.
     *
     * @param  string  $host  The host, as the URL names it.
     * @param  int  $port  The port.
     * @param  string  $address  The address the host was checked to resolve to.
     * @param  int  $timeoutSeconds  The time limit.
     * @param  int  $maxBytes  The size limit of the answer.
     * @param  \ArrayObject<int, true>  $tooLarge  Gains an entry when the answer passes the size limit.
     * @return array<string, mixed>
     */
    public function options(string $host, int $port, string $address, int $timeoutSeconds, int $maxBytes, \ArrayObject $tooLarge): array
    {
        $guard = static function (int|float $expected, int|float $received) use ($maxBytes, $tooLarge): void {
            if ($expected > $maxBytes || $received > $maxBytes) {
                $tooLarge->append(true);

                throw new \RuntimeException('The answer is larger than the size limit.');
            }
        };
        $curl = [];
        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            $curl[CURLOPT_RESOLVE] = [$host.':'.$port.':'.(str_contains($address, ':') ? '['.$address.']' : $address)];
        }

        return [
            'verify' => $this->authorities ?? true,
            'allow_redirects' => false,
            'protocols' => ['https'],
            'timeout' => $timeoutSeconds,
            'connect_timeout' => $timeoutSeconds,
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
     * Whether an address is one a call may reach without a named exception: global, and not multicast.
     * PHP's own test of a global address passes three IPv6 ranges that are not: the well-known NAT64
     * prefix 64:ff9b::/96, which is judged by the IPv4 address it carries; the local-use NAT64 prefix
     * 64:ff9b:1::/48, whose embedding the network chooses, so it is refused; and the site-local
     * fec0::/10, which is refused.
     *
     * @param  string  $address  An IPv4 or IPv6 address.
     */
    public static function isGlobal(string $address): bool
    {
        $packed = inet_pton($address);
        if ($packed === false) {
            return false;
        }
        if (strlen($packed) === 16) {
            if (str_starts_with($packed, "\x00\x64\xff\x9b\x00\x00\x00\x00\x00\x00\x00\x00")) {
                $embedded = inet_ntop(substr($packed, 12));

                return $embedded !== false && self::isGlobal($embedded);
            }
            if (str_starts_with($packed, "\x00\x64\xff\x9b\x00\x01") || (ord($packed[0]) === 0xFE && (ord($packed[1]) & 0xC0) === 0xC0)) {
                return false;
            }
        }
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }
        $first = ord($packed[0]);

        return strlen($packed) === 4 ? ($first < 224 || $first > 239) : $first !== 0xFF;
    }

    /**
     * Where a call to an address goes: its host, its port and the address checked; or why it may not.
     *
     * @param  string  $address  The address.
     * @return array{host: string, port: int, address: string}|Refusal A refusal with code `addressRefused`.
     */
    private function target(string $address): array|Refusal
    {
        $parts = parse_url($address);
        if ($parts === false || strtolower($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === '') {
            return self::refused('The address is not an HTTPS address.');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return self::refused('The address carries a user or a password.');
        }
        $host = strtolower(trim($parts['host'], '[]'));
        $port = $parts['port'] ?? 443;
        $isAddress = filter_var($host, FILTER_VALIDATE_IP) !== false;
        $resolved = $isAddress ? [$host] : $this->resolver->resolveAddresses($host);
        if ($resolved === []) {
            return self::refused('The address\'s host does not resolve.');
        }
        if (! $isAddress && in_array($host, $this->privateHosts(), true)) {
            return ['host' => $host, 'port' => $port, 'address' => $resolved[0]];
        }
        foreach ($resolved as $one) {
            if (! self::isGlobal($one)) {
                return self::refused('The address resolves to a private, loopback, link-local or reserved address.');
            }
        }

        return ['host' => $host, 'port' => $port, 'address' => $resolved[0]];
    }

    /**
     * The host names a person named as allowed to resolve to a private address.
     *
     * @return list<string>
     */
    private function privateHosts(): array
    {
        $hosts = [];
        foreach ($this->settings->structured(OutboundHttpSettings::PRIVATE_HOSTS) as $host) {
            if (is_string($host)) {
                $hosts[] = strtolower($host);
            }
        }

        return $hosts;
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
