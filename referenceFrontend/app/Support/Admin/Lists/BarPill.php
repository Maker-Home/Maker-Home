<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

/**
 * One filter on the list's bar, as its pill draws it (docs/design.md ADM-1): its label alone while it is
 * not set, and filled with what it is set to, as "Standing: Lapsed", while it is. A choice, yes or no, or a
 * record opens a menu of links, the first "Any", which clears it; a range of days or text opens a small
 * form with Apply, which sends the rest of the list's query beside its fields.
 */
final readonly class BarPill
{
    /**
     * @param  string  $field  The filter's first field, which names the pill.
     * @param  string  $label  The filter's label.
     * @param  string  $text  What the pill says: the label, or the label and what it is set to.
     * @param  bool  $set  Whether the address sets it.
     * @param  list<BarLink>  $choices  The menu's choices, Any first; none for a form.
     * @param  list<BarField>  $fields  The form's fields; none for a menu.
     * @param  array<string, string>  $kept  The rest of the list's query, which the form sends beside its fields.
     * @param  ?string  $clear  The list's address with the filter cleared, for a form's filter while it is set.
     */
    public function __construct(
        public string $field,
        public string $label,
        public string $text,
        public bool $set,
        public array $choices,
        public array $fields,
        public array $kept,
        public ?string $clear,
    ) {}
}
