<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * The outside hosts a checkout page must allow for a payment company's card fields, each under the
 * directive of the page's policy it is for (docs/design.md SEC-18, PAY-2): scripts, frames, connections,
 * images, style sheets and fonts. A plugin's manifest declares the most it will ever need; a checkout's presentation names
 * what that checkout needs, which is never more than the manifest declares, so a page allows only the
 * hosts that plugin's manifest names.
 *
 * A host is a name alone, served over HTTPS, lower case, with a wildcard only as its first label
 * (`*.example.com`); never an address with a scheme, a path or a port, which the frontend adds.
 */
final readonly class PaymentCheckoutHosts
{
    /** The most hosts one directive names. */
    public const int MAX_PER_DIRECTIVE = 20;

    /**
     * @param  list<string>  $scriptHosts  Where its scripts load from.
     * @param  list<string>  $frameHosts  Where its fields are framed from.
     * @param  list<string>  $connectHosts  What the fields' scripts call.
     * @param  list<string>  $imageHosts  Where its pictures load from.
     * @param  list<string>  $styleHosts  Where its style sheets load from.
     * @param  list<string>  $fontHosts  Where its fonts load from.
     *
     * @throws PluginNonsense When a host is not a host's name, or a directive names too many.
     */
    public function __construct(
        public array $scriptHosts = [],
        public array $frameHosts = [],
        public array $connectHosts = [],
        public array $imageHosts = [],
        public array $styleHosts = [],
        public array $fontHosts = [],
    ) {
        foreach ([$scriptHosts, $frameHosts, $connectHosts, $imageHosts, $styleHosts, $fontHosts] as $hosts) {
            if (count($hosts) > self::MAX_PER_DIRECTIVE) {
                throw new PluginNonsense('A directive names at most '.self::MAX_PER_DIRECTIVE.' hosts.');
            }
            foreach ($hosts as $host) {
                if (! self::isHost($host)) {
                    throw new PluginNonsense('A checkout host is a lower-case host name, with a wildcard only as its first label.');
                }
            }
        }
    }

    /**
     * Whether a text is a host as a checkout names one.
     *
     * @param  string  $host  The text.
     */
    public static function isHost(string $host): bool
    {
        return strlen($host) <= 253
            && preg_match('/^(\*\.)?([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]([a-z0-9-]{0,61}[a-z0-9])?\z/', $host) === 1;
    }

    /**
     * Whether every host this names, under each directive, is one the other names there, or one a
     * wildcard of the other covers.
     *
     * @param  self  $declared  The hosts a plugin's manifest declares.
     */
    public function within(self $declared): bool
    {
        return self::covered($this->scriptHosts, $declared->scriptHosts)
            && self::covered($this->frameHosts, $declared->frameHosts)
            && self::covered($this->connectHosts, $declared->connectHosts)
            && self::covered($this->imageHosts, $declared->imageHosts)
            && self::covered($this->styleHosts, $declared->styleHosts)
            && self::covered($this->fontHosts, $declared->fontHosts);
    }

    /**
     * Whether a host is one of some hosts, or under one of their wildcards.
     *
     * @param  string  $host  The host, which may itself be a wildcard.
     * @param  list<string>  $hosts  The hosts.
     */
    public static function allows(string $host, array $hosts): bool
    {
        foreach ($hosts as $allowed) {
            if ($allowed === $host || (str_starts_with($allowed, '*.') && ! str_starts_with($host, '*.') && str_ends_with($host, substr($allowed, 1)))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether every host of some is allowed by others.
     *
     * @param  list<string>  $hosts  The hosts asked for.
     * @param  list<string>  $allowed  The hosts allowed.
     */
    private static function covered(array $hosts, array $allowed): bool
    {
        foreach ($hosts as $host) {
            if (! self::allows($host, $allowed)) {
                return false;
            }
        }

        return true;
    }
}
