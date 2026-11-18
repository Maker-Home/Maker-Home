<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

/**
 * One radio of a menu of the list's bar (docs/design.md ADM-1): a filter's choice or an order, the value
 * the bar's form sends for it (empty for Any and for the list's own order), what it says, and whether the
 * address holds it now.
 */
final readonly class BarChoice
{
    /**
     * @param  string  $value  The value sent; empty for none.
     * @param  string  $label  What it says.
     * @param  bool  $checked  Whether the address holds it now.
     */
    public function __construct(
        public string $value,
        public string $label,
        public bool $checked,
    ) {}
}
