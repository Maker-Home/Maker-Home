<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Contracts\RandomSource;
use App\Support\PublicId;

/**
 * The text of a session pass (docs/design.md EVT-33, SEC-36, LOG-3): `mhp_` and {@see LENGTH} characters of
 * the alphabet the public ids use, which write 256 random bits from the system's random source.
 *
 * The fixed prefix tells a pass from the other types of credential, and lets one pasted somewhere public
 * be found by a search. The server keeps the SHA-256 of the whole text alone, as its fingerprint, and the
 * text exists only in the worker that sends the message it goes in. It is never written to a log, and a
 * dump hides it.
 */
final readonly class SessionPassText
{
    /** The fixed prefix every pass begins with. */
    public const string PREFIX = 'mhp_';

    /** The characters after the prefix: 43 base62 digits hold any 256-bit number. */
    public const int LENGTH = 43;

    /** How many random bytes a pass is made from. */
    public const int RANDOM_BYTES = 32;

    /** The shape of a pass's text. */
    private const string PATTERN = '/^mhp_[0-9A-Za-z]{43}\z/';

    /**
     * @param  string  $text  The whole text, of the shape {@see PATTERN}.
     */
    private function __construct(#[\SensitiveParameter] private string $text) {}

    /**
     * A new pass's text, from 256 random bits.
     *
     * @param  RandomSource  $random  The system's random source.
     */
    public static function made(RandomSource $random): self
    {
        return new self(self::PREFIX.self::base62($random->bytes(self::RANDOM_BYTES)));
    }

    /**
     * Read a text that should be a pass's, as a development sample names one.
     *
     * @param  string  $text  The text.
     * @return ?self Null when it is not the shape of a pass.
     */
    public static function parse(#[\SensitiveParameter] string $text): ?self
    {
        return preg_match(self::PATTERN, $text) === 1 ? new self($text) : null;
    }

    /**
     * The pass as it goes into its message, once.
     */
    public function text(): string
    {
        return $this->text;
    }

    /**
     * Its fingerprint, as the record keeps it: SHA-256 of the whole text, in hexadecimal.
     */
    public function fingerprint(): string
    {
        return hash('sha256', $this->text);
    }

    /**
     * Never show the text in a dump.
     *
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['text' => '(hidden)'];
    }

    /**
     * Bytes as a big-endian number written in {@see LENGTH} base62 digits, every bit kept.
     *
     * @param  string  $bytes  Exactly {@see RANDOM_BYTES} bytes.
     */
    private static function base62(#[\SensitiveParameter] string $bytes): string
    {
        /** @var list<int> $digitValues */
        $digitValues = array_values((array) unpack('C*', $bytes));
        $characters = '';
        for ($position = 0; $position < self::LENGTH; $position++) {
            $remainder = 0;
            foreach ($digitValues as $index => $byteValue) {
                $accumulated = ($remainder << 8) | $byteValue;
                $digitValues[$index] = intdiv($accumulated, 62);
                $remainder = $accumulated % 62;
            }
            $characters = PublicId::ALPHABET[$remainder].$characters;
        }

        return $characters;
    }
}
