<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

/**
 * A filter of an admin list that another page set, as the address holds it (docs/design.md ADM-1,
 * {@see ListFilter::setElsewhere()}): the bar draws no pill for it, and its form carries it in a hidden
 * field so Apply keeps it. The list's page says it in a line of its own, with the link that clears it.
 */
final readonly class BarSetElsewhere
{
    /**
     * @param  string  $field  The address's field.
     * @param  string  $label  The filter's label.
     * @param  string  $value  What the address holds.
     * @param  string  $clear  The list's address as it stands without it.
     */
    public function __construct(
        public string $field,
        public string $label,
        public string $value,
        public string $clear,
    ) {}
}
