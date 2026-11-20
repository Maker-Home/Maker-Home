<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

/**
 * One field of a small form of the list's bar (docs/design.md ADM-1): the search box, a text filter's
 * field, or a day of a range of days.
 */
final readonly class BarField
{
    /**
     * @param  string  $name  The address's field it sends.
     * @param  string  $label  Its label.
     * @param  string  $value  What the address holds now, or empty.
     * @param  string  $type  The input's type: `search`, `text` or `date`.
     * @param  bool  $disabled  Whether the person is not shown it, so it is drawn disabled and sends nothing.
     */
    public function __construct(
        public string $name,
        public string $label,
        public string $value,
        public string $type,
        public bool $disabled = false,
    ) {}
}
