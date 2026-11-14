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
 * The address must be Amazon's own: HTTPS, at most {@see MAXIMUM_ADDRESS_LENGTH} characters, a host of
 * the form `sns.<region>.amazonaws.com` (or `.com.cn`) with a region of the size Amazon's are, a path of
 * the form `/SimpleNotificationService-<id>.pem`, and no user, query or fragment; so an address a notice
 * names is bounded before it is ever logged. It is then fetched through the one checked call out
 * ({@see OutboundHttp::get()}), which checks the address at the call, connects to the address it checked,
 * verifies the certificate, takes HTTPS alone, follows no redirect and keeps to the time and size limits.
 * What it answers must be a PEM certificate of at most {@see MAXIMUM_BYTES}; anything else, and no
 * answer, is a certificate that cannot be had now. A certificate fetched, which is public, is kept for
 * the life of the object and in the provider's own memory for {@see KEPT_SECONDS}, by its address. What
 * bounds the calls out is a claim on the address, taken at once and for every process before the call
 * goes, which the door's transaction neither delays nor undoes (SEC-45): with nothing kept, one call
 * claims the fetch for {@see FAILED_KEPT_SECONDS}, and every notice that arrives meanwhile, while that
 * fetch is under way or after it failed, is answered as one that cannot be proven now, with no call out,
 * so Amazon sends it again. A fetch that fails is also remembered for that time, with why. A fetch asked
 * to be fresh goes out whatever is kept, at most once in {@see FRESH_EVERY_SECONDS} for an address, by a
 * claim of its own, so a stream of notices whose signatures fail cannot make a call out each. A call
 * killed half way leaves its claim to run out.
 */
final class SigningCertificates
{
    /** What the host of Amazon's notice service looks like, as Amazon's own validator checks it. */
    public const string HOST = '/^sns\.[a-z]{2}(-[a-z]{1,12}){1,3}-\d{1,2}\.amazonaws\.com(\.cn)?$/';

    /** The most characters an address of Amazon's has: theirs are far shorter. */
    public const int MAXIMUM_ADDRESS_LENGTH = 200;

    /** What the path of a signing certificate looks like. */
    public const string PATH = '/^\/SimpleNotificationService-[A-Za-z0-9]{1,64}\.pem$/';

    /** The largest answer taken: a certificate is a few kilobytes. */
    public const int MAXIMUM_BYTES = 65_536;

    /** How long a certificate fetched is kept, in seconds. */
    public const int KEPT_SECONDS = 21_600;

    /** How often a fresh fetch of one address goes out at most, in seconds. */
    public const int FRESH_EVERY_SECONDS = 600;

    /** How long a fetch that failed is remembered, in seconds, before the address is fetched again. */
    public const int FAILED_KEPT_SECONDS = 60;

    /** What a PEM certificate looks like, checked before it is read, since reading anything else warns. */
    private const string PEM = '/^\s*-----BEGIN CERTIFICATE-----\r?\n[A-Za-z0-9+\/=\r\n]+-----END CERTIFICATE-----\s*$/';

    /** @var array<string, string> The certificates fetched, by address. */
    private array $fetched = [];

    /**
     * The port has a default, so that the registry gives none: only a test, which serves the certificate
     * from a listener of its own, names one.
     *
     * @param  OutboundHttp  $outbound  The one checked call to an address from a setting.
     * @param  ?int  $port  The port the address is fetched on; null in use, the port of HTTPS, which an
     *                      address of Amazon's never names.
     */
    public function __construct(
        private readonly OutboundHttp $outbound,
        private readonly ?int $port = null,
    ) {}

    /**
     * Whether an address is one of Amazon's signing certificates by its form.
     *
     * @param  string  $address  The address.
     */
    public static function isAmazons(string $address): bool
    {
        if (strlen($address) > self::MAXIMUM_ADDRESS_LENGTH) {
            return false;
        }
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
        $known = $this->fetched[$address] ?? $kept->get($key);
        if (! $fresh && $known !== null) {
            return $this->fetched[$address] = $known;
        }
        if (! self::isAmazons($address)) {
            return new Refusal(RefusalCode::AddressRefused, 'The signing certificate\'s address is not one of Amazon\'s.', 'The address in the settings is not an Amazon signing certificate\'s.', ['signingCertificateAddress' => 'Not an Amazon signing certificate\'s address.']);
        }
        $failed = $kept->get('failed:'.$key);
        if ($failed !== null) {
            return self::unavailable($failed);
        }
        if ($known !== null && ! $kept->claim('fresh:'.$key, self::FRESH_EVERY_SECONDS)) {
            // A fresh fetch of this address went out within the time: the kept certificate is the answer.
            return $this->fetched[$address] = $known;
        }
        if ($known === null && ! $kept->claim('fetch:'.$key, self::FAILED_KEPT_SECONDS)) {
            return self::unavailable('Amazon\'s signing certificate is being fetched by another call, or could not be fetched a moment ago.');
        }
        $answer = $this->outbound->get($this->port === null ? $address : (string) preg_replace('/^(https:\/\/[^\/]+)/', '$1:'.$this->port, $address), ['Accept' => 'application/x-pem-file']);
        if ($answer instanceof Refusal) {
            return $answer;
        }
        $body = $answer->body;
        if ($answer->failure === 'noAnswer') {
            return $this->failed($key, $kept, 'Amazon\'s signing certificate could not be fetched in time.');
        }
        if (! $answer->succeeded() || $answer->status !== 200 || $body === null || ! self::isCertificate($body)) {
            return $this->failed($key, $kept, 'Amazon did not answer with a certificate at the signing certificate\'s address.');
        }

        $kept->put($key, $body, self::KEPT_SECONDS);

        return $this->fetched[$address] = $body;
    }

    /**
     * Whether a body is one PEM certificate of at most {@see MAXIMUM_BYTES} that reads. The shape is
     * matched first, and a read that fails in any way is no certificate.
     *
     * @param  string  $body  The body fetched.
     */
    private static function isCertificate(string $body): bool
    {
        if (strlen($body) > self::MAXIMUM_BYTES || preg_match(self::PEM, $body) !== 1) {
            return false;
        }
        try {
            return @openssl_x509_read($body) !== false;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Remember that a fetch failed, so the address is not fetched again for a while, and answer why.
     *
     * @param  string  $key  The address's key in the provider's memory.
     * @param  ProviderCache  $kept  The provider's memory.
     * @param  string  $why  Why, for an admin.
     */
    private function failed(string $key, ProviderCache $kept, string $why): Refusal
    {
        $kept->put('failed:'.$key, $why, self::FAILED_KEPT_SECONDS);

        return self::unavailable($why);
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
