<?php

declare(strict_types=1);

namespace App\Support\Join;

/**
 * One of the organization's reasons to join, as the Become a member page draws it under What membership
 * includes (docs/design.md POR-18, MEM-4): a line of the setting, plain text. A line of the form
 * `Title: words` is read as its title, drawn bold, and the words after it; any other line is words alone.
 */
final readonly class ReasonToJoin
{
    /** A title and its words: the text before the first colon that a space follows, and the rest. */
    private const string TITLED = '/^([^:]+):\s+(\S.*)$/u';

    /**
     * @param  ?string  $title  The line's title, drawn bold; null for a line that has none.
     * @param  string  $words  The words of the line, after its title where it has one.
     */
    public function __construct(
        public ?string $title,
        public string $words,
    ) {}

    /**
     * The reasons, one for each line that holds anything, in the order written.
     *
     * @param  ?string  $reasons  The reasons to join as the organization's read gives them; null for none.
     * @return list<self> Empty for none.
     */
    public static function lines(?string $reasons): array
    {
        $lines = [];
        foreach (preg_split('/\r\n|\r|\n/', $reasons ?? '') ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $lines[] = preg_match(self::TITLED, $line, $parts) === 1 ? new self(trim($parts[1]), $parts[2]) : new self(null, $line);
        }

        return $lines;
    }
}
