<?php

declare(strict_types=1);

namespace App\Support\Documents;

/**
 * The name a file is put at on a document, as a path names it (docs/design.md CNT-1): letters, digits, dots,
 * hyphens and underscores, beginning with a letter or a digit, so it is one plain path segment and a name
 * a browser saves a download under as it is.
 */
final readonly class DocumentFileName
{
    /** What a name is, without delimiters. */
    public const string PATTERN = '^[A-Za-z0-9][A-Za-z0-9._-]{0,119}$';

    /** The most characters a name has. */
    public const int MAX_LENGTH = 120;

    /**
     * @param  string  $value  The name.
     *
     * @throws \InvalidArgumentException When it is not a name {@see PATTERN} allows.
     */
    public function __construct(public string $value)
    {
        if (! self::isName($value)) {
            throw new \InvalidArgumentException('A document file\'s name is letters, digits, dots, hyphens and underscores.');
        }
    }

    /**
     * Whether a text is a name.
     *
     * @param  string  $text  The text, exactly as sent.
     */
    public static function isName(string $text): bool
    {
        return preg_match('/'.self::PATTERN.'/D', $text) === 1;
    }

    /**
     * The name without its last extension, which a download's type gives back.
     */
    public function stem(): string
    {
        $dot = strrpos($this->value, '.');

        return $dot === false || $dot === 0 ? $this->value : substr($this->value, 0, $dot);
    }
}
