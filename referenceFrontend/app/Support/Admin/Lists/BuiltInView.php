<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

/**
 * One built-in view of an admin list (docs/design.md ADM-1): a name, and a query of the list's own fields,
 * by the values its address holds. It is declared with the list, so nobody changes or removes it. A list
 * whose address holds exactly this query, the page left out, has this view open.
 */
final readonly class BuiltInView
{
    /**
     * @param  string  $name  What the Views menu says, and the button while it is open.
     * @param  array<string, string>  $query  The list's fields it sets, by the values the address holds.
     */
    public function __construct(
        public string $name,
        public array $query,
    ) {}
}
