<?php

declare(strict_types=1);

namespace App\Support\People;

use App\Enums\People\ProfileFieldVisibility;

/**
 * A field the organization defines, as an admin asks for it (docs/design.md MEM-13, DIR-1).
 */
final readonly class NewProfileField
{
    /**
     * @param  string  $key  The key that names it, lowerCamelCase, never changed.
     * @param  string  $name  Its name, as a person reads it.
     * @param  ProfileFieldVisibility  $visibility  Who sees a person's value of it.
     * @param  bool  $inDirectory  Whether a member may show their value in the directory.
     */
    public function __construct(
        public string $key,
        public string $name,
        public ProfileFieldVisibility $visibility,
        public bool $inDirectory,
    ) {}
}
