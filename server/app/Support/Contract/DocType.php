<?php

declare(strict_types=1);

namespace App\Support\Contract;

/**
 * One alternative of a type written in a doc comment, such as `list<BlockedAddress>`: its name, which is
 * a class resolved against the file's imports or a lower-case keyword (`list`, `string`, `null`), and the
 * types between its angle brackets, each a union of alternatives.
 */
final readonly class DocType
{
    /** The keywords a doc type may name besides classes. */
    public const array KEYWORDS = ['string', 'int', 'float', 'bool', 'true', 'false', 'null', 'array', 'list', 'mixed', 'object'];

    /**
     * @param  string  $name  A class name without its leading backslash, or a keyword from {@see KEYWORDS}.
     * @param  list<list<DocType>>  $arguments  What is between its angle brackets, each argument a union.
     */
    public function __construct(
        public string $name,
        public array $arguments = [],
    ) {}

    /**
     * Whether the type is a keyword and not a class.
     */
    public function isKeyword(): bool
    {
        return in_array($this->name, self::KEYWORDS, true);
    }

    /**
     * The type as text, for an error.
     */
    public function text(): string
    {
        if ($this->arguments === []) {
            return $this->name;
        }

        return $this->name.'<'.implode(', ', array_map(static fn (array $union): string => self::unionText($union), $this->arguments)).'>';
    }

    /**
     * A union as text.
     *
     * @param  list<DocType>  $union  The alternatives.
     */
    public static function unionText(array $union): string
    {
        return implode('|', array_map(static fn (DocType $type): string => $type->text(), $union));
    }
}
