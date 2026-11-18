<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

/**
 * One built-in view in the Views menu of the list's bar (docs/design.md ADM-1): what it says, and the
 * list's address with its filters, so picking it opens it at once, with script off too, as a link and not
 * through the bar's form; and whether it is the open view.
 */
final readonly class BarLink
{
    /**
     * @param  string  $label  What it says.
     * @param  string  $href  The list's address with its filters, at the first page.
     * @param  bool  $current  Whether it is the open view.
     */
    public function __construct(
        public string $label,
        public string $href,
        public bool $current,
    ) {}
}
