<?php

declare(strict_types=1);

namespace App\Support\Hardware;

use App\Contracts\RandomSource;

/**
 * The text of a set-up code (docs/design.md R586, LOG-3): `mhs_` and {@see LENGTH} characters of
 * {@see ALPHABET}, drawn one by one from the system's random source, 16 characters in all.
 *
 * The fixed prefix tells a scanned set-up code from a credential, as `mhk_` begins a key and `mhc_` a
 * printed code. The alphabet is upper case and leaves out the characters a person misreads (0, 1, I, L,
 * O and U), so a code can be typed from a screen. The server keeps the SHA-256 of the whole text alone,
 * as its fingerprint, and the text exists only while it is being made and shown, or checked. Only the
 * exact form is a code: nothing is changed in what is sent. It is never written to a log, and a dump
 * hides it.
 */
final readonly class SetUpCodeText
{
    /** The fixed prefix every set-up code begins with. */
    public const string PREFIX = 'mhs_';

    /** The characters after the prefix. */
    public const int LENGTH = 12;

    /** The characters a code is written in: 30 of them, upper case, with none a person misreads. */
    public const string ALPHABET = '23456789ABCDEFGHJKMNPQRSTVWXYZ';

    /** The shape of a code's text. */
    private const string PATTERN = '/^mhs_[2-9A-HJKMNP-TV-Z]{12}\z/';

    /**
     * @param  string  $text  The whole text, of the shape {@see PATTERN}.
     */
    private function __construct(#[\SensitiveParameter] private string $text) {}

    /**
     * A new code's text, each character drawn from the system's random source.
     *
     * @param  RandomSource  $random  The system's random source.
     */
    public static function made(RandomSource $random): self
    {
        $text = self::PREFIX;
        for ($position = 0; $position < self::LENGTH; $position++) {
            $text .= self::ALPHABET[$random->integer(0, strlen(self::ALPHABET) - 1)];
        }

        return new self($text);
    }

    /**
     * Read a text sent as a code.
     *
     * @param  string  $text  The text, exactly as sent.
     * @return ?self Null when it is not the exact shape of a code.
     */
    public static function parse(#[\SensitiveParameter] string $text): ?self
    {
        return preg_match(self::PATTERN, $text) === 1 ? new self($text) : null;
    }

    /**
     * The code as it is shown, once.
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
}
