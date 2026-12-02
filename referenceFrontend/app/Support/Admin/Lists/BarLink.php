<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

/**
 * One link of the list's bar (docs/design.md ADM-1): a built-in view in the Views menu, or "Find a person…"
 * in a person's pill, or "Show choices…" in a record's pill. What it says, and where it leads: for a view, the list's address with its filters,
 * so picking it opens it at once, with script off too, as a link and not through the bar's form; whether
 * it is the open view; and whether it is drawn disabled, for a person who may not use it.
 */
final readonly class BarLink
{
    /**
     * @param  string  $label  What it says.
     * @param  string  $href  The list's address with its filters, at the first page.
     * @param  bool  $current  Whether it is the open view.
     * @param  bool  $disabled  Whether the person may not use it, so it is drawn disabled and leads nowhere.
     */
    public function __construct(
        public string $label,
        public string $href,
        public bool $current,
        public bool $disabled = false,
    ) {}
}
