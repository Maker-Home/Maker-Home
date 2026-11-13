<?php

declare(strict_types=1);

namespace Tests\Support\Standards;

/**
 * One breach of a parse rule of the coding standards: where it is and which rule.
 */
final readonly class Finding
{
    /**
     * @param  string  $file  The file, from the repository's root.
     * @param  string  $function  The function or class it is in, or `-` at file level.
     * @param  string  $rule  The rule's code, such as `phpdoc`.
     * @param  string  $detail  What was found.
     */
    public function __construct(
        public string $file,
        public string $function,
        public string $rule,
        public string $detail,
    ) {}

    /**
     * The finding as one line: file, function, rule, detail.
     */
    public function line(): string
    {
        return $this->file.'  '.$this->function.'  '.$this->rule.': '.$this->detail;
    }
}
