<?php

declare(strict_types=1);

namespace App\Http\Resources\People;

use App\Enums\People\ProfileFieldVisibility;
use App\Models\People\ProfileField as ProfileFieldRecord;

/**
 * A field the organization defines for people's profiles, as the API gives it (docs/design.md MEM-13,
 * DIR-1): its key, its name, who sees a person's value of it, and whether a member may show their value
 * in the website directory.
 */
final readonly class ProfileField
{
    /**
     * @param  string  $key  Its key, which names it in a path and never changes.
     * @param  string  $name  Its name.
     * @param  ProfileFieldVisibility  $visibility  Who sees a person's value of it.
     * @param  bool  $inWebsiteDirectory  Whether a member may choose to show their value in the website directory, and be found by it there.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  \DateTimeInterface  $updatedAt  When it last changed.
     */
    public function __construct(
        public string $key,
        public string $name,
        public ProfileFieldVisibility $visibility,
        public bool $inWebsiteDirectory,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $updatedAt,
    ) {}

    /**
     * The answer for a field.
     *
     * @param  ProfileFieldRecord  $field  The field.
     */
    public static function of(ProfileFieldRecord $field): self
    {
        return new self($field->key, $field->name, $field->visibility, $field->in_website_directory, $field->created_at, $field->updated_at);
    }
}
