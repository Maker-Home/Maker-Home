<?php

declare(strict_types=1);

namespace App\Http\Resources\People;

use App\Enums\Catalogue\Permission;
use App\Enums\People\ProfileFieldType;
use App\Enums\People\ProfileFieldVisibility;
use App\Models\People\ProfileField as ProfileFieldRecord;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\ShownWith;

/**
 * A field the organization defines for people's profiles, as the API gives it (MEM-13,
 * DIR-1): its key, its name, its type and its choices, who sees a person's value of it, whether a member may
 * show their value in the website directory, and, to a caller who manages the fields, how many people have
 * a value of it.
 */
#[Example(['key' => 'tShirtSize', 'name' => 'T-shirt size', 'type' => 'choice', 'choices' => ['S', 'M', 'L', 'XL'], 'visibility' => 'admin', 'inWebsiteDirectory' => false, 'valueCount' => 57, 'createdAt' => '2030-01-15T14:05:00Z', 'updatedAt' => '2030-03-02T19:40:00Z'])]
final readonly class ProfileField
{
    /**
     * @param  string  $key  Its key, which names it in a path and never changes.
     * @param  string  $name  Its name.
     * @param  ProfileFieldType  $type  What a person's value of it is; it never changes.
     * @param  ?list<string>  $choices  Its choices, in the order people see them, for a field of type choice or multipleChoice; null for the others.
     * @param  ProfileFieldVisibility  $visibility  Who sees a person's value of it.
     * @param  bool  $inWebsiteDirectory  Whether a member may choose to show their value in the website directory, and be found by it there.
     * @param  ?int  $valueCount  How many people have a value of it now. Given only to a caller who manages the fields. Derived.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  \DateTimeInterface  $updatedAt  When it last changed.
     */
    public function __construct(
        public string $key,
        public string $name,
        public ProfileFieldType $type,
        public ?array $choices,
        public ProfileFieldVisibility $visibility,
        public bool $inWebsiteDirectory,
        #[ShownWith(Permission::MembersProfileFieldEdit, Permission::MembersProfileFieldDelete)] #[MayBeLeftOut] #[Derived] public ?int $valueCount,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $updatedAt,
    ) {}

    /**
     * The answer for a field.
     *
     * @param  ProfileFieldRecord  $field  The field.
     * @param  int  $valueCount  How many people have a value of it now.
     */
    public static function of(ProfileFieldRecord $field, int $valueCount): self
    {
        return new self($field->key, $field->name, $field->type, $field->choices, $field->visibility, $field->in_website_directory, $valueCount, $field->created_at, $field->updated_at);
    }
}
