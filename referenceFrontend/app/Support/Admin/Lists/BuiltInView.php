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

    /**
     * The built-in view of the retired records alone, Deleted as the screens call them, which every list of a record that retires offers the
     * same, beside its filter ({@see ListFilter::retired()}).
     */
    public static function retired(): self
    {
        return new self('Deleted', [ListFilter::RETIRED => 'yes']);
    }

    /**
     * The view's key in the address's field of the open view ({@see ListDeclaration::VIEW}), so a list
     * opened from it keeps its name after a change: `built-in-` and its name in lower case, words joined by
     * hyphens, which a saved view's id, of letters and digits alone, can never be.
     */
    public function key(): string
    {
        return 'built-in-'.trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($this->name)), '-');
    }
}
