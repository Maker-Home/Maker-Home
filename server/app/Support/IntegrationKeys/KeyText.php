<?php

declare(strict_types=1);

namespace App\Support\IntegrationKeys;

use App\Support\PublicId;

/**
 * The text of an integration key (docs/design.md API-22): `mhk_<short id>_<secret>`.
 *
 * The fixed prefix lets a key pasted somewhere public be found by a search. The short id names the key
 * without showing it, and is how a presented key is found. The secret is {@see SECRET_LENGTH} base62
 * characters, about 190 random bits, and is kept on the server only as its SHA-256 hash. The text is
 * held for as long as it is being shown or checked, and is never written to a log.
 */
final readonly class KeyText
{
    /** The fixed prefix every key begins with. */
    public const string PREFIX = 'mhk_';

    /** The characters of the short id. */
    public const int SHORT_ID_LENGTH = 12;

    /** The characters of the secret: 32 base62 characters are about 190 bits. */
    public const int SECRET_LENGTH = 32;

    /** The shape of a key's text. */
    private const string PATTERN = '/^mhk_([0-9A-Za-z]{12})_([0-9A-Za-z]{32})\z/';

    /**
     * @param  string  $shortId  The short id.
     * @param  string  $secret  The secret.
     */
    public function __construct(
        public string $shortId,
        #[\SensitiveParameter] public string $secret,
    ) {}

    /**
     * Read a presented key.
     *
     * @param  string  $text  The key as sent.
     * @return ?self Null when the text is not the shape of a key.
     */
    public static function parse(#[\SensitiveParameter] string $text): ?self
    {
        if (preg_match(self::PATTERN, $text, $parts) !== 1) {
            return null;
        }

        return new self($parts[1], $parts[2]);
    }

    /**
     * The key as it is shown, once.
     */
    public function text(): string
    {
        return self::PREFIX.$this->shortId.'_'.$this->secret;
    }

    /**
     * The secret's hash, as the record keeps it.
     */
    public function secretHash(): string
    {
        return self::hashOf($this->secret);
    }

    /**
     * The hash of a secret: SHA-256, in hexadecimal.
     *
     * @param  string  $secret  The secret.
     */
    public static function hashOf(#[\SensitiveParameter] string $secret): string
    {
        return hash('sha256', $secret);
    }

    /**
     * Whether the secret is the one a hash was made from, compared in constant time.
     *
     * @param  string  $storedHash  The record's hash.
     */
    public function matches(string $storedHash): bool
    {
        return hash_equals($storedHash, $this->secretHash());
    }

    /**
     * The alphabet both parts are written in: the public id's base62.
     */
    public static function alphabet(): string
    {
        return PublicId::ALPHABET;
    }

    /**
     * Never show the secret in a dump.
     *
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['shortId' => $this->shortId, 'secret' => '(hidden)'];
    }
}
