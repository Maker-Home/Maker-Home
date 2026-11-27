<?php

declare(strict_types=1);

namespace App\Support\AccessCards;

/**
 * An access card's number, as a reader at a desk types it (docs/design.md ACC-6, LOG-3): 1 to
 * {@see MAXIMUM_LENGTH} letters and digits, kept as given and checked as given. A number written as a
 * card's facility code and card number, as a 26-bit card carries them, is first written in its one form
 * ({@see written()}). It is matched to a card whatever zeros lead it and whatever case its letters have,
 * in the one place a number is digested, the access cards' digest. It is a secret: it is never written to a log, a dump hides it, and it cannot be
 * serialized into a job or a cache.
 */
final readonly class AccessCardNumber
{
    /** The longest number taken. */
    public const int MAXIMUM_LENGTH = 64;

    /** The shape of a number. */
    public const string PATTERN = '/^[0-9A-Za-z]{1,64}\z/';

    /** A facility code and a card number, joined by a dash or a space, as a 26-bit card's are written. */
    public const string FACILITY_AND_CARD = '/^([0-9]{1,3})[- ]([0-9]{1,5})\z/';

    /** The largest facility code and card number a 26-bit card holds. */
    private const int LARGEST_FACILITY = 255;

    private const int LARGEST_CARD = 65535;

    /**
     * @param  string  $text  The number, of the shape {@see PATTERN}.
     */
    private function __construct(#[\SensitiveParameter] private string $text) {}

    /**
     * Read a number.
     *
     * @param  string  $text  The text.
     * @return ?self Null when it is not the shape of a number.
     */
    public static function parse(#[\SensitiveParameter] string $text): ?self
    {
        $text = self::written($text);

        return preg_match(self::PATTERN, $text) === 1 ? new self($text) : null;
    }

    /**
     * A text in the one form of a number written as a 26-bit card's facility code and card number: the
     * facility code, then the card number in five digits, so `123-45678` is `12345678` and `123 4567` is
     * `12304567`, which is what a reader on the card's wires sends. A facility code above 255 or a card
     * number above 65535 is no 26-bit card's. Any other text is answered as it is.
     *
     * @param  string  $text  The text.
     */
    public static function written(#[\SensitiveParameter] string $text): string
    {
        if (preg_match(self::FACILITY_AND_CARD, $text, $parts) !== 1) {
            return $text;
        }
        $facility = (int) $parts[1];
        $card = (int) $parts[2];
        if ($facility > self::LARGEST_FACILITY || $card > self::LARGEST_CARD) {
            return $text;
        }

        return $facility.str_pad((string) $card, 5, '0', STR_PAD_LEFT);
    }

    /**
     * The number itself, for its digest and its encryption alone.
     */
    public function text(): string
    {
        return $this->text;
    }

    /**
     * Never show the number in a dump.
     *
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['text' => '(hidden)'];
    }

    /**
     * Never serialized: a job's payload or a cache would keep the number.
     *
     * @return array<string, mixed>
     *
     * @throws \LogicException Always.
     */
    public function __serialize(): array
    {
        throw new \LogicException('An access card\'s number is never serialized.');
    }
}
