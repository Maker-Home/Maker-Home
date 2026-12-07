<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\PaymentPresentationType;
use App\Support\Integrations\PaymentCardDigits;
use App\Support\Integrations\PaymentFields;

/**
 * How a checkout shows a payment plugin's way to pay (docs/design.md section 8.2, PAY-2, SEC-18): one
 * of two types. `fields`: the outside scripts the page loads, the hosts it must allow under each
 * directive, and a settings object for the plugin's own small script, which mounts the fields and
 * hands back what the payer's entry gave; the settings are a few named values of text, whole numbers or
 * yes or no, and hold no secret, since the page reads them: the guarded plugin treats as nonsense a
 * presentation that carries the value of any setting its manifest marks secret. A script may carry the
 * integrity value its company publishes for it, which the page writes with it, so that a changed file
 * at the company's host does not run (SEC-18, R360). Where the company's script writes elements of its own
 * into the page, which a strict policy blocks, the presentation names the `data-` attribute that script
 * reads the page's nonce from: the page then makes a nonce for that one answer, allows it in its policy
 * and writes it on each outside script, both as `nonce` and under that attribute. A
 * `redirect`: the address the payer is sent to, which brings them back to the checkout's return or
 * cancel address. Either way no card reaches the system (PAY-1).
 */
final readonly class PaymentPresentation
{
    /** The most outside scripts a page loads for one checkout. */
    public const int MAX_SCRIPTS = 5;

    /** The most settings a checkout gives the plugin's own script. */
    public const int MAX_SETTINGS = 30;

    /** The most characters a setting's text value has. */
    public const int SETTING_MAX_LENGTH = 2048;

    /** What a script's integrity value looks like: a digest of the SHA-2 family, named and in base 64. */
    private const string INTEGRITY = '/^sha(256|384|512)-[A-Za-z0-9+\/]{43,86}={0,2}\z/';

    /** The most characters the name of the attribute a script reads the nonce from has. */
    public const int NONCE_ATTRIBUTE_MAX_LENGTH = 64;

    /** What that name looks like: `data-` and then lower-case letters, digits and hyphens, beginning with a letter or a digit. */
    public const string NONCE_ATTRIBUTE = '/^data-[a-z0-9][a-z0-9-]*\z/';

    /**
     * @param  PaymentPresentationType  $type  Which type it is.
     * @param  list<string>  $scripts  The outside scripts the page loads, each an address, HTTPS or HTTP on a localhost name, on one of the script hosts; fields only.
     * @param  PaymentCheckoutHosts  $hosts  The hosts the page must allow; none for a redirect.
     * @param  array<string, string|int|bool|null>  $settings  What the plugin's own script is given; fields only.
     * @param  ?string  $address  Where the payer is sent; a redirect only.
     * @param  array<string, string>  $integrity  The integrity value of each script that has one, by its address; fields only.
     * @param  ?string  $nonceAttribute  The `data-` attribute the company's script reads the page's nonce from; null where it needs none, and always for a redirect.
     *
     * @throws PluginNonsense When it does not hold what its type needs, or holds what it must not.
     */
    private function __construct(
        public PaymentPresentationType $type,
        public array $scripts,
        public PaymentCheckoutHosts $hosts,
        public array $settings,
        public ?string $address,
        public array $integrity = [],
        public ?string $nonceAttribute = null,
    ) {
        if ($type === PaymentPresentationType::Redirect) {
            if ($address === null || ! PaymentFields::isAddress($address)) {
                throw new PluginNonsense('A redirect sends the payer to an absolute address, HTTPS or HTTP on a localhost name.');
            }

            return;
        }
        if (count($scripts) > self::MAX_SCRIPTS) {
            throw new PluginNonsense('A checkout loads at most '.self::MAX_SCRIPTS.' outside scripts.');
        }
        foreach ($scripts as $script) {
            $host = parse_url($script, PHP_URL_HOST);
            if (! PaymentFields::isAddress($script) || ! is_string($host) || ! PaymentCheckoutHosts::allows(strtolower($host), $hosts->scriptHosts)) {
                throw new PluginNonsense('Each outside script is an address, HTTPS or HTTP on a localhost name, on one of the script hosts it names.');
            }
        }
        if (! self::isIntegrityOf($integrity, $scripts)) {
            throw new PluginNonsense('An integrity value is a SHA-2 digest, in base 64, of one of the scripts it loads.');
        }
        if ($nonceAttribute !== null && ! self::isNonceAttribute($nonceAttribute)) {
            throw new PluginNonsense('The attribute a script reads the nonce from is named data- and then lower-case letters, digits and hyphens, in at most '.self::NONCE_ATTRIBUTE_MAX_LENGTH.' characters.');
        }
        if (count($settings) > self::MAX_SETTINGS) {
            throw new PluginNonsense('A checkout gives its script at most '.self::MAX_SETTINGS.' settings.');
        }
        if (! self::arePlainSettings($settings)) {
            throw new PluginNonsense('A checkout\'s settings are named in letters and digits, and each is short text, a whole number, yes or no, or nothing.');
        }
        if (PaymentCardDigits::otherText()->anyHolds($settings)) {
            throw new PluginNonsense('The settings of a checkout hold no card number.');
        }
    }

    /**
     * Whether a name is one the page may write as the attribute a script reads the nonce from: `data-`
     * and then lower-case letters, digits and hyphens, short enough, so that it can never close the tag
     * or name an attribute that does anything.
     *
     * @param  string  $name  The name given.
     */
    public static function isNonceAttribute(string $name): bool
    {
        return strlen($name) <= self::NONCE_ATTRIBUTE_MAX_LENGTH && preg_match(self::NONCE_ATTRIBUTE, $name) === 1;
    }

    /**
     * Whether what a plugin gave as integrity values names only scripts it loads, each with a digest of
     * the SHA-2 family in base 64, whatever its types claim.
     *
     * @param  array<array-key, mixed>  $integrity  What it gave.
     * @param  list<string>  $scripts  The scripts it loads.
     */
    private static function isIntegrityOf(array $integrity, array $scripts): bool
    {
        foreach ($integrity as $script => $value) {
            if (! in_array($script, $scripts, true) || ! is_string($value) || preg_match(self::INTEGRITY, $value) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether what a plugin gave as settings is named in letters and digits and holds only short
     * text, whole numbers, yes or no and nothing, whatever its types claim.
     *
     * @param  array<array-key, mixed>  $settings  What it gave.
     */
    private static function arePlainSettings(array $settings): bool
    {
        foreach ($settings as $key => $value) {
            if (! is_string($key) || preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}\z/', $key) !== 1
                || ! (is_string($value) || is_int($value) || is_bool($value) || $value === null)
                || (is_string($value) && strlen($value) > self::SETTING_MAX_LENGTH)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The payment company's own fields, mounted on the checkout page.
     *
     * @param  list<string>  $scripts  The outside scripts the page loads.
     * @param  PaymentCheckoutHosts  $hosts  The hosts the page must allow.
     * @param  array<string, string|int|bool|null>  $settings  What the plugin's own script is given: no secret.
     * @param  array<string, string>  $integrity  The integrity value its company publishes for a script, by the script's address.
     * @param  ?string  $nonceAttribute  The `data-` attribute the company's script reads the page's nonce from; null where it needs none.
     *
     * @throws PluginNonsense As the constructor.
     */
    public static function fields(array $scripts, PaymentCheckoutHosts $hosts, array $settings = [], array $integrity = [], ?string $nonceAttribute = null): self
    {
        return new self(PaymentPresentationType::Fields, $scripts, $hosts, $settings, null, $integrity, $nonceAttribute);
    }

    /**
     * The payment company's own page, which the payer is sent to.
     *
     * @param  string  $address  Where the payer is sent.
     *
     * @throws PluginNonsense As the constructor.
     */
    public static function redirect(string $address): self
    {
        return new self(PaymentPresentationType::Redirect, [], new PaymentCheckoutHosts, [], $address);
    }
}
