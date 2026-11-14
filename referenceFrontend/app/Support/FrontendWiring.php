<?php

declare(strict_types=1);

namespace App\Support;

/**
 * What the frontend needs to reach the server, as `config/frontend.php` read it from the environment.
 *
 * A value is checked when it is first asked for, not at start: the public pages, the tests of the
 * pages and the checks run without the server's credentials, and the first call that needs a missing
 * one stops loudly, naming the variable, and never falls back to a built-in value (docs/design.md SEC-4).
 */
final readonly class FrontendWiring
{
    /**
     * The header the front states a browser's scheme in when MH_FRONT_SCHEME_HEADER names none: the one
     * most fronts state it in. No request on the connector's listener can be taken for HTTPS without one.
     */
    public const string DEFAULT_FRONT_SCHEME_HEADER = 'X-Forwarded-Proto';

    /**
     * @param  string  $apiUrl  The API's address as the frontend reaches it; empty when unset.
     * @param  string  $signInUrl  The server's address as a person's browser reaches it; empty when unset.
     * @param  string  $frontendKey  The frontend's integration key; empty when unset.
     * @param  string  $clientId  The frontend's id as a registered client; empty when unset.
     * @param  string  $clientSecret  The frontend's client secret; empty when unset.
     * @param  string  $sourceUrl  The address of the source, linked from every page; empty when unset.
     * @param  string  $frontAddressHeader  The front's address header; empty when none is believed.
     * @param  string  $frontScheme  The header the front states a browser's scheme in; empty for the
     *                               usual one.
     * @param  string  $frontendAddresses  The frontend's own addresses, separated by commas; empty when
     *                                     unset.
     */
    public function __construct(
        private string $apiUrl,
        private string $signInUrl,
        private string $frontendKey,
        private string $clientId,
        private string $clientSecret,
        private string $sourceUrl,
        public string $frontAddressHeader,
        private string $frontScheme = '',
        private string $frontendAddresses = '',
    ) {}

    /**
     * Read the values from the frontend's configuration.
     *
     * @param  array<string, mixed>  $configuration  The `frontend` block of the configuration.
     */
    public static function fromConfiguration(array $configuration): self
    {
        $text = static fn (string $key): string => is_string($configuration[$key] ?? null) ? $configuration[$key] : '';

        return new self(
            $text('api_url'),
            $text('sign_in_url'),
            $text('frontend_key'),
            $text('client_id'),
            $text('client_secret'),
            $text('source_url'),
            $text('front_address_header'),
            $text('front_scheme_header'),
            $text('frontend_addresses'),
        );
    }

    /**
     * The header the front states the scheme a browser reached it by in, read only on the connector's
     * listener: the one MH_FRONT_SCHEME_HEADER names, or the usual one when it names none.
     */
    public function frontSchemeHeader(): string
    {
        return $this->frontScheme === '' ? self::DEFAULT_FRONT_SCHEME_HEADER : $this->frontScheme;
    }

    /**
     * The API's address, with no slash at the end.
     *
     * @throws \RuntimeException When MH_API_URL is not set.
     */
    public function apiUrl(): string
    {
        return rtrim(self::required($this->apiUrl, 'MH_API_URL'), '/');
    }

    /**
     * The server's address as a browser reaches it, with no slash at the end.
     *
     * @throws \RuntimeException When MH_SIGN_IN_URL is not set.
     */
    public function signInUrl(): string
    {
        return rtrim(self::required($this->signInUrl, 'MH_SIGN_IN_URL'), '/');
    }

    /**
     * The frontend's integration key.
     *
     * @throws \RuntimeException When MH_FRONTEND_KEY is not set.
     */
    public function frontendKey(): string
    {
        return self::required($this->frontendKey, 'MH_FRONTEND_KEY');
    }

    /**
     * The id of the frontend's integration key, the part of its text a log may name: the key is
     * `mhk_<id>_<secret>` (API-22).
     *
     * @return ?string Null when the key is not set or not of that form.
     */
    public function frontendKeyId(): ?string
    {
        return preg_match('/^mhk_([0-9A-Za-z]+)_[0-9A-Za-z]+\z/', $this->frontendKey, $parts) === 1 ? $parts[1] : null;
    }

    /**
     * The frontend's id as a registered client.
     *
     * @throws \RuntimeException When MH_CLIENT_ID is not set.
     */
    public function clientId(): string
    {
        return self::required($this->clientId, 'MH_CLIENT_ID');
    }

    /**
     * The frontend's client secret.
     *
     * @throws \RuntimeException When MH_CLIENT_SECRET is not set.
     */
    public function clientSecret(): string
    {
        return self::required($this->clientSecret, 'MH_CLIENT_SECRET');
    }

    /**
     * The address of the source that every page links to (POR-17).
     *
     * @throws \RuntimeException When MH_SOURCE_URL is not set.
     */
    public function sourceUrl(): string
    {
        return self::required($this->sourceUrl, 'MH_SOURCE_URL');
    }

    /**
     * The frontend's own addresses, as MH_FRONTEND_ADDRESSES lists them, each in canonical form: the
     * scheme and the host in lower case, and a default port left out (docs/design.md API-17). The server
     * takes a stated address only where it is, in that form, the origin of one of the return addresses
     * of the client the frontend's key names.
     *
     * @return non-empty-list<string>
     *
     * @throws \RuntimeException When MH_FRONTEND_ADDRESSES is not set, or holds what is not an address
     *                           of a site (a scheme of http or https and a host, with no path, query or
     *                           credentials).
     */
    public function frontendAddresses(): array
    {
        $addresses = [];
        foreach (explode(',', self::required(trim($this->frontendAddresses), 'MH_FRONTEND_ADDRESSES')) as $listed) {
            $address = self::origin(trim($listed));
            if ($address === null) {
                throw new \RuntimeException('MH_FRONTEND_ADDRESSES holds something that is not the address of a site: each is a scheme, a host and a port where it is not the default, such as https://members.example.org, separated by commas.');
            }
            $addresses[] = $address;
        }

        return array_values(array_unique($addresses));
    }

    /**
     * The frontend's address to state to the server for a request: the one the browser used where it is
     * one of the frontend's own addresses, and otherwise the first of them. The address the browser
     * used is only matched against the list, so a Host the browser sent is never stated as it came.
     *
     * @param  string  $used  The scheme and host the browser used, with a port where it named one.
     *
     * @throws \RuntimeException When MH_FRONTEND_ADDRESSES is not set or holds what is not an address.
     */
    public function addressToState(string $used): string
    {
        $addresses = $this->frontendAddresses();
        $origin = self::origin($used);

        return $origin !== null && in_array($origin, $addresses, true) ? $origin : $addresses[0];
    }

    /**
     * An address of a site in canonical form.
     *
     * @param  string  $address  An address such as https://Members.Example.org:443.
     * @return ?string The scheme, host and a port that is not the default, such as
     *                 https://members.example.org; null when it is not the address of a site.
     */
    private static function origin(string $address): ?string
    {
        $parts = parse_url($address);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host']) || $parts['host'] === ''
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || ! in_array($parts['path'] ?? '', ['', '/'], true)) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        if (! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }
        $port = $parts['port'] ?? null;
        $default = $scheme === 'https' ? 443 : 80;

        return $scheme.'://'.strtolower($parts['host']).($port === null || $port === $default ? '' : ':'.$port);
    }

    /**
     * A value that must be set.
     *
     * @param  string  $value  The value; empty when unset.
     * @param  string  $variableName  The variable it comes from, for the message.
     *
     * @throws \RuntimeException When it is empty.
     */
    private static function required(string $value, string $variableName): string
    {
        if ($value === '') {
            throw new \RuntimeException("{$variableName} is not set: the frontend's environment block in the compose files gives it.");
        }

        return $value;
    }
}
