<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Enums\Programs\InstructorEditableField;
use App\Support\Programs\EditableFieldItem;

/**
 * The fields of one person a caller may set through the programs they teach the person in (docs/design.md
 * EVT-1, MEM-13), as the permission function decides it: each item once, in the order the programs list
 * them.
 */
final readonly class ProgramFieldAccess
{
    /**
     * @param  list<EditableFieldItem>  $items  The fields, each once.
     * @param  list<GrantRef>  $grants  The holdings that gave them, each once.
     * @param  list<string>  $programs  The public ids of the programs they were given through, each once.
     */
    public function __construct(
        public array $items,
        public array $grants = [],
        public array $programs = [],
    ) {}

    /**
     * Nothing.
     */
    public static function none(): self
    {
        return new self([]);
    }

    /**
     * Whether it gives an item: a built-in field, or one of the organization's by its key.
     *
     * @param  EditableFieldItem  $item  The item.
     */
    public function isItemGranted(EditableFieldItem $item): bool
    {
        foreach ($this->items as $given) {
            if ($given->identity() === $item->identity()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether it gives a built-in field.
     *
     * @param  InstructorEditableField  $field  The field, not `profileField`.
     */
    public function isGranted(InstructorEditableField $field): bool
    {
        foreach ($this->items as $item) {
            if ($item->field === $field) {
                return true;
            }
        }

        return false;
    }

    /**
     * The keys of the organization's fields it gives.
     *
     * @return list<string>
     */
    public function profileFieldKeys(): array
    {
        $keys = [];
        foreach ($this->items as $item) {
            if ($item->field === InstructorEditableField::ProfileField && $item->profileFieldKey !== null) {
                $keys[] = $item->profileFieldKey;
            }
        }

        return $keys;
    }
}
