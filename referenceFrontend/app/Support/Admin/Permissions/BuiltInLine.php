<?php

declare(strict_types=1);

namespace App\Support\Admin\Permissions;

/**
 * One line of a block of built-in permissions: who, then what they may do, in the built-in permissions'
 * own words, as "The payer · An adult of the household: View memberships".
 */
final readonly class BuiltInLine
{
    /**
     * @param  list<string>  $holders  The holders' titles, as the catalogue of relationships gives them; a pair that must hold at once is one title.
     * @param  list<string>  $words  The words of each built-in permission they hold, in the catalogue's order.
     */
    public function __construct(
        public array $holders,
        public array $words,
    ) {}

    /**
     * The line as one text, which the search reads: the holders, then what they may do.
     */
    public function text(): string
    {
        return implode(' · ', $this->holders).': '.implode(' · ', $this->words);
    }
}
