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
