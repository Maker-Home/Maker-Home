<?php

declare(strict_types=1);

namespace App\Support\AccessCards;

/**
 * An access card's number, as a reader at a desk types it (docs/design.md ACC-6, LOG-3): 1 to
 * {@see MAXIMUM_LENGTH} letters and digits, kept exactly as given and checked as given. It is matched to a
 * card whatever zeros lead it and whatever case its letters have, in the one place a number is digested,
 * the access cards' digest. It is a secret: it is never written to a log, a dump hides it, and it cannot be
 * serialized into a job or a cache.
 */
final readonly class AccessCardNumber
{
    /** The longest number taken. */
    public const int MAXIMUM_LENGTH = 64;

    /** The shape of a number. */
    public const string PATTERN = '/^[0-9A-Za-z]{1,64}\z/';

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
        return preg_match(self::PATTERN, $text) === 1 ? new self($text) : null;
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
