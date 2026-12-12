<?php

declare(strict_types=1);

namespace App\Services\Hooks;

use App\Contracts\Hooks\BuildingHttp;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Hooks\OutboundHttpSettings;
use App\Support\Hooks\OutboundResponse;
use App\Support\IntegrationKeys\IntegrationKeySettings;
use App\Support\RateLimits\IpAddress;
use App\Support\Refusal;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\HttpClientException;
use Psr\Http\Message\ResponseInterface;

/**
 * Calls a piece of hardware inside the building over Laravel's HTTP client, with the checks of
 * {@see BuildingHttp} at every call (docs/design.md SEC-65, HW-7). The address is an IP address, so nothing
 * is resolved and nothing can point elsewhere between the check and the call.
 */
final readonly class CheckedBuildingHttp implements BuildingHttp
{
    /** The seconds connecting may take. */
    public const float CONNECT_SECONDS = 0.5;

    /** The seconds the whole call may take. */
    public const int TIMEOUT_SECONDS = 3;

    /** The lowest port a piece may listen on. */
    public const int LOWEST_PORT = 1024;

    /** The path a piece listens on. */
    public const string PATH = '/hook';

    /** The path a piece whose key is sent listens on for it, before it has any setting (HW-4). */
    public const string SET_UP_PATH = '/setUp';

    /** The port a piece whose key is sent listens on for it, before it has any setting (HW-4). */
    public const int SET_UP_PORT = 8437;

    /** The seconds the send of a key may take: the piece checks the key with the server before it answers. */
    public const int SET_UP_SECONDS = 15;

    /** The seconds the question before a key is made may take: whether the piece is there and will take one. */
    public const int PROBE_SECONDS = 5;

    /**
     * @param  Factory  $http  Laravel's HTTP client.
     * @param  SettingsReader  $settings  The building's network and the size limit.
     */
    public function __construct(
        private Factory $http,
        private SettingsReader $settings,
    ) {}

    /**
     * The address of a piece's listener: the address its call came from, and the port it reported.
     *
     * @param  string  $address  An IP address, as text.
     * @param  int  $port  The port.
     */
    public static function addressOf(string $address, int $port): string
    {
        return 'http://'.(str_contains($address, ':') ? '['.$address.']' : $address).':'.$port.self::PATH;
    }

    /**
     * The address a piece whose key is sent takes it at: its IP address, the fixed port and the fixed path.
     *
     * @param  string  $address  An IP address, as text.
     */
    public static function setUpAddressOf(string $address): string
    {
        return 'http://'.(str_contains($address, ':') ? '['.$address.']' : $address).':'.self::SET_UP_PORT.self::SET_UP_PATH;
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
     * Send a body by POST to an address that passes the checks.
     *
     * @param  string  $address  The address.
     * @param  string  $body  The body, which may carry a key.
     * @param  array<string, string>  $headers  The headers.
     * @param  int  $seconds  How long the whole call may take.
     * @return OutboundResponse|Refusal A refusal with code `addressRefused`.
     */
    #[\Override]
    public function post(string $address, #[\SensitiveParameter] string $body, array $headers, int $seconds = self::TIMEOUT_SECONDS): OutboundResponse|Refusal
    {
        return $this->call('POST', $address, $body, $headers, $seconds);
    }

    /**
     * Ask an address that passes the checks by GET, with no body.
     *
     * @param  string  $address  The address.
     * @param  int  $seconds  How long the whole call may take.
     * @return OutboundResponse|Refusal A refusal with code `addressRefused`.
     */
    #[\Override]
    public function get(string $address, int $seconds): OutboundResponse|Refusal
    {
        return $this->call('GET', $address, '', [], $seconds);
    }

    /**
     * Make one call to an address that passes the checks, held to the size limit both ways.
     *
     * @param  'GET'|'POST'  $method  The method.
     * @param  string  $address  The address.
     * @param  string  $body  The body, empty for a GET.
     * @param  array<string, string>  $headers  The headers.
     * @param  int  $seconds  How long the whole call may take.
     */
    private function call(string $method, string $address, #[\SensitiveParameter] string $body, array $headers, int $seconds): OutboundResponse|Refusal
    {
        $target = $this->target($address);
        if ($target instanceof Refusal) {
            return $target;
        }
        $maxBytes = $this->settings->integer(OutboundHttpSettings::MAX_BYTES);
        if (strlen($body) > $maxBytes) {
            return new OutboundResponse(null, 'bodyTooLarge');
        }
        $tooLarge = new \ArrayObject;
        $guard = static function (int|float $expected, int|float $received) use ($maxBytes, $tooLarge): void {
            if ($expected > $maxBytes || $received > $maxBytes) {
                $tooLarge->append(true);
                throw new \RuntimeException('The answer is larger than the size limit.');
            }
        };
        try {
            $request = $this->http->withOptions([
                'allow_redirects' => false,
                'protocols' => ['http'],
                'timeout' => $seconds,
                'connect_timeout' => self::CONNECT_SECONDS,
                'on_headers' => static function (ResponseInterface $response) use ($guard): void {
                    $length = $response->getHeaderLine('Content-Length');
                    $guard(is_numeric($length) ? (int) $length : 0, 0);
                },
                'progress' => static function (int|float $downloadTotal, int|float $downloaded) use ($guard): void {
                    $guard($downloadTotal, $downloaded);
                },
            ])->withHeaders($headers);
            $response = $method === 'GET' ? $request->get($address) : $request->withBody($body, $headers['Content-Type'] ?? 'application/json')->post($address);
        } catch (HttpClientException|GuzzleException) {
            return new OutboundResponse(null, count($tooLarge) > 0 ? 'tooLarge' : 'noAnswer');
        }

        return count($tooLarge) > 0 ? new OutboundResponse($response->status(), 'tooLarge') : new OutboundResponse($response->status(), null);
    }

    /**
     * The IP address an address calls, or why it may not be called.
     *
     * @param  string  $address  The address.
     */
    private function target(string $address): string|Refusal
    {
        $parts = parse_url($address);
        if ($parts === false || ($parts['scheme'] ?? '') !== 'http' || ($parts['host'] ?? '') === '') {
            return self::refused('The address is not a plain http address.');
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return self::refused('The address carries a user, a password, a query or a fragment.');
        }
        if (! in_array($parts['path'] ?? '', [self::PATH, self::SET_UP_PATH], true)) {
            return self::refused('The address\'s path is not /hook or /setUp.');
        }
        $port = $parts['port'] ?? 0;
        if ($parts['path'] === self::SET_UP_PATH && $port !== self::SET_UP_PORT) {
            return self::refused('A key is sent to /setUp at port 8437 alone.');
        }
        if ($port < self::LOWEST_PORT) {
            return self::refused('The address\'s port is not from 1024 to 65535.');
        }
        $host = trim($parts['host'], '[]');
        $ip = filter_var($host, FILTER_VALIDATE_IP) === false ? null : IpAddress::parse($host);
        if ($ip === null) {
            return self::refused('The address\'s host is not an IP address.');
        }
        if (self::isLocalOnly($ip)) {
            return self::refused('The address is loopback, link-local, multicast or unspecified.');
        }
        foreach (IntegrationKeySettings::buildingNetwork($this->settings->structured(IntegrationKeySettings::BUILDING_NETWORK_RANGES)) as $range) {
            if ($range->contains($ip)) {
                return $host;
            }
        }

        return self::refused('The address is outside the building\'s network.');
    }

    /**
     * Whether an address is one no piece of the building is reached at: loopback, link-local, multicast or
     * unspecified.
     *
     * @param  IpAddress  $ip  The address.
     */
    private static function isLocalOnly(IpAddress $ip): bool
    {
        $bytes = $ip->bytes;
        if (strlen($bytes) === 4) {
            $first = ord($bytes[0]);

            return $first === 127 || $first === 0 || ($first === 169 && ord($bytes[1]) === 254) || ($first >= 224 && $first <= 239) || $bytes === "\xFF\xFF\xFF\xFF";
        }

        return $bytes === str_repeat("\x00", 15)."\x01" || $bytes === str_repeat("\x00", 16)
            || (ord($bytes[0]) === 0xFE && (ord($bytes[1]) & 0xC0) === 0x80) || ord($bytes[0]) === 0xFF;
    }

    /**
     * The refusal of an address.
     *
     * @param  string  $why  Why, for the developer.
     */
    private static function refused(string $why): Refusal
    {
        return new Refusal(RefusalCode::AddressRefused, 'The server may not call this address.', $why.' (SEC-65)', ['hookPort' => 'The server may not call this hardware at the address its call came from.']);
    }
}
