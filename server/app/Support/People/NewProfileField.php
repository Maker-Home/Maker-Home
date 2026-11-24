<?php

declare(strict_types=1);

namespace App\Support\People;

use App\Enums\People\ProfileFieldType;
use App\Enums\People\ProfileFieldVisibility;

/**
 * A field the organization defines, as an admin asks for it (docs/design.md MEM-13, DIR-1): its key, its
 * name, who sees a value, whether it is offered in the website directory, its type and its choices.
 */
final readonly class NewProfileField
{
    /**
     * @param  string  $key  The key that names it, lowerCamelCase, never changed.
     * @param  string  $name  Its name, as a person reads it.
     * @param  ProfileFieldVisibility  $visibility  Who sees a person's value of it.
     * @param  bool  $inWebsiteDirectory  Whether a member may show their value in the website directory.
     * @param  ProfileFieldType  $type  What a value of it is; never changed.
     * @param  ?list<string>  $choices  Its choices as sent, for a type that has them; null where none were sent.
     */
    public function __construct(
        public string $key,
        public string $name,
        public ProfileFieldVisibility $visibility,
        public bool $inWebsiteDirectory,
        public ProfileFieldType $type = ProfileFieldType::Text,
        public ?array $choices = null,
    ) {}
}
