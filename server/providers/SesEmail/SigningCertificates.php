<?php

declare(strict_types=1);

namespace Providers\SesEmail;

use App\Contracts\Hooks\OutboundHttp;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Psr\Http\Message\ResponseInterface;

/**
 * Fetches the certificate Amazon signs a topic's notices with (docs/design.md SEC-26, SEC-65): only from
 * the address in the provider's settings, never from one a notice names.
 *
 * The address must be Amazon's own: HTTPS, a host of the form `sns.<region>.amazonaws.com` (or `.com.cn`),
 * a path of the form `/SimpleNotificationService-<id>.pem`, and no user, query or fragment. It is then
 * put to the checks of the one checked call out ({@see OutboundHttp::check()}) at each fetch, and fetched
 * with the certificate verified, no redirect followed, HTTPS only, and the time and size limits. What it
 * answers must be a PEM certificate. A certificate fetched is kept for the life of the object, which the
 * registry makes afresh for each call.
 */
final class SigningCertificates
{
    /** What the host of Amazon's notice service looks like, as Amazon's own validator checks it. */
    public const string HOST = '/^sns\.[a-z]{2}(-[a-z]+)+-\d{1,2}\.amazonaws\.com(\.cn)?$/';

    /** What the path of a signing certificate looks like. */
    public const string PATH = '/^\/SimpleNotificationService-[A-Za-z0-9]{1,64}\.pem$/';

    /** The seconds a fetch may take. */
    public const int TIMEOUT_SECONDS = 10;

    /** The largest answer taken: a certificate is a few kilobytes. */
    public const int MAXIMUM_BYTES = 65_536;

    /** @var array<string, string> The certificates fetched, by address. */
    private array $fetched = [];

    /**
     * @param  Factory  $http  Laravel's HTTP client.
     * @param  OutboundHttp  $outbound  The checks of every call to an address from a setting.
     */
    public function __construct(
        private readonly Factory $http,
        private readonly OutboundHttp $outbound,
    ) {}

    /**
     * Whether an address is one of Amazon's signing certificates by its form.
     *
     * @param  string  $address  The address.
     */
    public static function isAmazons(string $address): bool
    {
        $parts = parse_url($address);
        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) || isset($parts['port'])) {
            return false;
        }

        return preg_match(self::HOST, $parts['host'] ?? '') === 1 && preg_match(self::PATH, $parts['path'] ?? '') === 1;
    }

    /**
     * The certificate at an address from the settings.
     *
     * @param  string  $address  The address.
     * @return string|Refusal The certificate as PEM text; a refusal with code `addressRefused` for an
     *                        address that is not Amazon's or fails the checks, or `unavailable` when it
     *                        could not be fetched.
     */
    public function fetch(string $address): string|Refusal
    {
        if (isset($this->fetched[$address])) {
            return $this->fetched[$address];
        }
        if (! self::isAmazons($address)) {
            return new Refusal(RefusalCode::AddressRefused, 'The signing certificate\'s address is not one of Amazon\'s.', 'The address in the settings is not an Amazon signing certificate\'s.', ['signingCertificateAddress' => 'Not an Amazon signing certificate\'s address.']);
        }
        $checked = $this->outbound->check($address);
        if ($checked instanceof Refusal) {
            return $checked;
        }
        try {
            $response = $this->http->withOptions($this->options())->get($address);
        } catch (ConnectionException|TransferException) {
            return self::unavailable('Amazon\'s signing certificate could not be fetched in time.');
        }
        $body = $response->body();
        if ($response->status() !== 200 || strlen($body) > self::MAXIMUM_BYTES || openssl_x509_read($body) === false) {
            return self::unavailable('Amazon did not answer with a certificate at the signing certificate\'s address.');
        }

        return $this->fetched[$address] = $body;
    }

    /**
     * The client's options: the certificate verified, no redirect, HTTPS only, and the two limits.
     *
     * @return array<string, mixed>
     */
    private function options(): array
    {
        $guard = static function (int|float $expected, int|float $received): void {
            if ($expected > self::MAXIMUM_BYTES || $received > self::MAXIMUM_BYTES) {
                throw new \RuntimeException('The answer is larger than a certificate.');
            }
        };

        return [
            'verify' => true,
            'allow_redirects' => false,
            'timeout' => self::TIMEOUT_SECONDS,
            'connect_timeout' => self::TIMEOUT_SECONDS,
            'curl' => [CURLOPT_PROTOCOLS => CURLPROTO_HTTPS],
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
     * The refusal of a certificate that could not be had now.
     *
     * @param  string  $why  Why, for an admin.
     */
    private static function unavailable(string $why): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, $why, 'The signing certificate could not be fetched.');
    }
}
