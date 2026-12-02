<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

/**
 * One filter on the list's bar, as its pill draws it (docs/design.md ADM-1): its label alone while it is
 * not set, and filled with what it is set to, as "Standing: Lapsed", while it is. Its fields belong to the
 * bar's one form, so nothing is sent until Apply: a choice, yes or no, or a record opens a menu of radios,
 * "Any" first; text opens its field; a range of days opens its panel ({@see BarRange}): its two day fields,
 * and where the operation also takes a preset, the modes beside them. A filter that is not shown from the start can be
 * removed: while the address sets it, "Remove filter" is the list's address without it. A person opens a menu
 * of radios, "Any" and the person chosen, with "Find a person…", the kit's search of the roll ({@see $find}). A
 * filter of a record whose value the address does not set holds "Any" alone, with the link to its choices
 * ({@see $choicesFrom}), which are fetched when it is opened. A
 * filter whose field the person is not shown is drawn disabled where it would stand, unset, with no field
 * of the form and no choice read, saying the kit's sentence of a missing permission; one offered only beside
 * another ({@see ListFilter::onlyWith()}) is drawn so while that other is not set, saying its own words
 * ({@see $reason}).
 */
final readonly class BarPill
{
    /**
     * @param  string  $field  The filter's first field, which names the pill.
     * @param  string  $label  The filter's label.
     * @param  string  $text  What the pill says: the label, or the label and what it is set to.
     * @param  bool  $set  Whether the address sets it.
     * @param  bool  $removable  Whether it is not shown from the start, so it is added and removed.
     * @param  list<BarChoice>  $choices  The menu's radios, Any first; none for fields.
     * @param  list<BarField>  $fields  Its fields; none for a menu.
     * @param  ?string  $remove  The list's address without it, for a removable filter the address sets; null otherwise.
     * @param  ?BarRange  $range  For a range of days, its panel, which holds its fields; null otherwise.
     * @param  bool  $disabled  Whether the person is not shown its field, so it is drawn disabled and sends nothing.
     * @param  ?BarLink  $find  For a person, "Find a person…", the search of the roll that sets it; null otherwise.
     * @param  ?string  $reason  For a disabled pill, what it says in place of the kit's sentence of a missing permission; null for that sentence.
     * @param  ?BarLink  $choicesFrom  For a record whose choices were not read when the page opened, "Show choices…", the page of its choices, which the pill fetches when it is opened; null otherwise.
     */
    public function __construct(
        public string $field,
        public string $label,
        public string $text,
        public bool $set,
        public bool $removable,
        public array $choices,
        public array $fields,
        public ?string $remove,
        public ?BarRange $range = null,
        public bool $disabled = false,
        public ?BarLink $find = null,
        public ?string $reason = null,
        public ?BarLink $choicesFrom = null,
    ) {}
}
