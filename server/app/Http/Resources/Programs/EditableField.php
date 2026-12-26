<?php

declare(strict_types=1);

namespace App\Http\Resources\Programs;

use App\Enums\Programs\InstructorEditableField;
use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Programs\EditableFieldItem;

/**
 * One field a program lets its instructors set for its students, as the API gives it (EVT-1, MEM-13).
 */
#[Example(['field' => 'profileField', 'profileFieldKey' => 'tShirtSize'])]
final readonly class EditableField
{
    /**
     * @param  InstructorEditableField  $field  The field: one of a person's own, or `profileField`, one of the organization's.
     * @param  ?string  $profileFieldKey  The key of the organization's field, given exactly where the field is `profileField`.
     */
    public function __construct(
        public InstructorEditableField $field,
        #[MayBeLeftOut] public ?string $profileFieldKey,
    ) {}

    /**
     * The answer for one item.
     *
     * @param  EditableFieldItem  $item  The item.
     */
    public static function of(EditableFieldItem $item): self
    {
        return new self($item->field, $item->profileFieldKey);
    }
}
