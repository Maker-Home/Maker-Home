<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

/**
 * One radio of a menu of the list's bar (docs/design.md ADM-1): a filter's choice or an order, the value
 * the bar's form sends for it (empty for Any and for the list's own order), what it says, whether the
 * address holds it now, and whether it is drawn disabled: an order whose field the person is not shown.
 */
final readonly class BarChoice
{
    /**
     * @param  string  $value  The value sent; empty for none.
     * @param  string  $label  What it says.
     * @param  bool  $checked  Whether the address holds it now.
     * @param  bool  $disabled  Whether the person is not shown it, so it is drawn disabled and sends nothing.
     */
    public function __construct(
        public string $value,
        public string $label,
        public bool $checked,
        public bool $disabled = false,
    ) {}
}
