<?php

declare(strict_types=1);

namespace App\Support\Search;

/**
 * Where the search engine is and the key it takes (docs/design.md ADM-13, D261, OPS-21): the host name, the
 * port and the key from the server's environment block, as the database's come from it. The server calls
 * the engine at {@see address()}, on the system's own network, with that key, which is the engine's own.
 *
 * There is none where the host name or the key is empty, or the port is not a port: search is then not set
 * up. The key is never shown in a dump.
 */
final readonly class SearchEngineConfiguration
{
    /** The variable that names the engine's host. */
    public const string HOSTNAME_VARIABLE = 'MH_SEARCH_HOSTNAME';

    /** The variable that gives the engine's port. */
    public const string PORT_VARIABLE = 'MH_SEARCH_PORT';

    /** The variable that holds the engine's key. */
    public const string KEY_VARIABLE = 'MH_SEARCH_KEY';

    /** The port where the variable is unset. */
    public const int DEFAULT_PORT = 8108;

    /**
     * @param  string  $hostname  The engine's host name, in lower case.
     * @param  int  $port  Its port.
     * @param  string  $key  The key it takes.
     */
    private function __construct(
        public string $hostname,
        public int $port,
        #[\SensitiveParameter] public string $key,
    ) {}

    /**
     * The configuration from the three values as the environment gives them; null where search is not set up.
     *
     * @param  string|int|bool|null  $hostname  The host name, as the environment gives it; null where unset.
     * @param  string|int|bool|null  $port  The port, as the environment gives it; null where unset.
     * @param  string|int|bool|null  $key  The key, as the environment gives it; null where unset.
     */
    public static function fromValues(mixed $hostname, mixed $port, #[\SensitiveParameter] mixed $key): ?self
    {
        if (self::missingVariable($hostname, $port, $key) !== null) {
            return null;
        }

        return new self(strtolower(self::text($hostname)), self::port($port) ?? self::DEFAULT_PORT, self::text($key));
    }

    /**
     * The variable that keeps search from being set up: the first of the host name and the key that is
     * empty, or the port where it is set and is not a port. Null where search is set up.
     *
     * @param  string|int|bool|null  $hostname  The host name.
     * @param  string|int|bool|null  $port  The port.
     * @param  string|int|bool|null  $key  The key.
     */
    public static function missingVariable(mixed $hostname, mixed $port, #[\SensitiveParameter] mixed $key): ?string
    {
        if (self::text($hostname) === '') {
            return self::HOSTNAME_VARIABLE;
        }
        if (self::text($port) !== '' && self::port($port) === null) {
            return self::PORT_VARIABLE;
        }
        if (self::text($key) === '') {
            return self::KEY_VARIABLE;
        }

        return null;
    }

    /**
     * The engine's address: http, its host and its port, with no slash at its end.
     */
    public function address(): string
    {
        return "http://{$this->hostname}:{$this->port}";
    }

    /**
     * The engine as it is named among the services of the system's own: its host and its port.
     */
    public function ownService(): string
    {
        return "{$this->hostname}:{$this->port}";
    }

    /**
     * The configuration without the key, for a dump.
     *
     * @return array<string, string|int>
     */
    public function __debugInfo(): array
    {
        return ['hostname' => $this->hostname, 'port' => $this->port];
    }

    /**
     * A value as trimmed text; empty for anything that is not text or a whole number.
     *
     * @param  string|int|bool|null  $value  The value.
     */
    private static function text(#[\SensitiveParameter] mixed $value): string
    {
        return is_string($value) || is_int($value) ? trim((string) $value) : '';
    }

    /**
     * A value as a port from 1 to 65535; null where it is unset or is not one.
     *
     * @param  string|int|bool|null  $value  The value.
     */
    private static function port(mixed $value): ?int
    {
        $text = self::text($value);
        if ($text === '' || preg_match('/^[0-9]{1,5}\z/', $text) !== 1) {
            return null;
        }
        $port = (int) $text;

        return $port >= 1 && $port <= 65535 ? $port : null;
    }
}
