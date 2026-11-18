<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

/**
 * One choice of a menu of the list's bar (docs/design.md ADM-1): what it says, and the list's address with
 * it chosen, so a choice applies at once, with script off too; and whether the address holds it now.
 */
final readonly class BarLink
{
    /**
     * @param  string  $label  What it says.
     * @param  string  $href  The list's address with it chosen, at the first page.
     * @param  bool  $current  Whether the address holds it now.
     */
    public function __construct(
        public string $label,
        public string $href,
        public bool $current,
    ) {}
}
