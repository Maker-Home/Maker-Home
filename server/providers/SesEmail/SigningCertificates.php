<?php

declare(strict_types=1);

namespace Providers\SesEmail;

use App\Contracts\Capabilities\ProviderCache;
use App\Contracts\Hooks\OutboundHttp;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * Fetches the certificate Amazon signs a topic's notices with (docs/design.md SEC-26, SEC-65): only from
 * the address in the provider's settings, never from one a notice names.
 *
 * The address must be Amazon's own: HTTPS, a host of the form `sns.<region>.amazonaws.com` (or `.com.cn`),
 * a path of the form `/SimpleNotificationService-<id>.pem`, and no user, query or fragment. It is then
 * fetched through the one checked call out ({@see OutboundHttp::get()}), which checks the address at the
 * call, connects to the address it checked, verifies the certificate, takes HTTPS alone, follows no
 * redirect and keeps to the time and size limits. What it answers must be a PEM certificate of at most
 * {@see MAXIMUM_BYTES}. A certificate fetched, which is public, is kept for the life of the object and in
 * the provider's own memory for {@see KEPT_SECONDS}, by its address, so a burst of notices makes one call
 * out and not one each (SEC-45). A fetch asked to be fresh goes out whatever is kept, at most once in
 * {@see FRESH_EVERY_SECONDS} for an address, so a stream of notices whose signatures fail cannot make a
 * call out each.
 */
final class SigningCertificates
{
    /** What the host of Amazon's notice service looks like, as Amazon's own validator checks it. */
    public const string HOST = '/^sns\.[a-z]{2}(-[a-z]+)+-\d{1,2}\.amazonaws\.com(\.cn)?$/';

    /** What the path of a signing certificate looks like. */
    public const string PATH = '/^\/SimpleNotificationService-[A-Za-z0-9]{1,64}\.pem$/';

    /** The largest answer taken: a certificate is a few kilobytes. */
    public const int MAXIMUM_BYTES = 65_536;

    /** How long a certificate fetched is kept, in seconds. */
    public const int KEPT_SECONDS = 21_600;

    /** How often a fresh fetch of one address goes out at most, in seconds. */
    public const int FRESH_EVERY_SECONDS = 600;

    /** @var array<string, string> The certificates fetched, by address. */
    private array $fetched = [];

    /**
     * @param  OutboundHttp  $outbound  The one checked call to an address from a setting.
     */
    public function __construct(private readonly OutboundHttp $outbound) {}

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
     * The certificate at an address from the settings: the one kept, or one fetched now.
     *
     * @param  string  $address  The address.
     * @param  ProviderCache  $kept  The provider's memory, where a certificate is kept.
     * @param  bool  $fresh  Whether to fetch it again whatever is kept, as when a signature failed under
     *                       the kept one; at most once in {@see FRESH_EVERY_SECONDS}, else the kept one.
     * @return string|Refusal The certificate as PEM text; a refusal with code `addressRefused` for an
     *                        address that is not Amazon's or fails the checks, or `unavailable` when it
     *                        could not be fetched.
     */
    public function fetch(string $address, ProviderCache $kept, bool $fresh = false): string|Refusal
    {
        $key = 'signingCertificate:'.$address;
        $fresh = $fresh && $kept->get('fresh:'.$key) === null;
        $known = $this->fetched[$address] ?? $kept->get($key);
        if (! $fresh && $known !== null) {
            return $this->fetched[$address] = $known;
        }
        if (! self::isAmazons($address)) {
            return new Refusal(RefusalCode::AddressRefused, 'The signing certificate\'s address is not one of Amazon\'s.', 'The address in the settings is not an Amazon signing certificate\'s.', ['signingCertificateAddress' => 'Not an Amazon signing certificate\'s address.']);
        }
        $answer = $this->outbound->get($address, ['Accept' => 'application/x-pem-file']);
        if ($answer instanceof Refusal) {
            return $answer;
        }
        $body = $answer->body;
        if ($answer->failure === 'noAnswer') {
            return self::unavailable('Amazon\'s signing certificate could not be fetched in time.');
        }
        if (! $answer->succeeded() || $answer->status !== 200 || $body === null || strlen($body) > self::MAXIMUM_BYTES || openssl_x509_read($body) === false) {
            return self::unavailable('Amazon did not answer with a certificate at the signing certificate\'s address.');
        }

        $kept->put($key, $body, self::KEPT_SECONDS);
        if ($fresh) {
            $kept->put('fresh:'.$key, '1', self::FRESH_EVERY_SECONDS);
        }

        return $this->fetched[$address] = $body;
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
