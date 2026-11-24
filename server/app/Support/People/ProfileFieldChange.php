<?php

declare(strict_types=1);

namespace App\Support\People;

use App\Enums\People\ProfileFieldVisibility;

/**
 * What changes of a field the organization defines (docs/design.md MEM-13, DIR-1): each part sent, and
 * nothing else. Its key and its type never change.
 */
final readonly class ProfileFieldChange
{
    /**
     * @param  ?string  $name  Its new name; null to keep it.
     * @param  ?ProfileFieldVisibility  $visibility  Who sees a value of it from now on; null to keep it.
     * @param  ?bool  $inWebsiteDirectory  Whether a member may show their value in the website directory; null to keep it.
     * @param  ?list<string>  $choices  Its whole list of choices as it will stand, for a field of a type that has them; null to keep it.
     */
    public function __construct(
        public ?string $name = null,
        public ?ProfileFieldVisibility $visibility = null,
        public ?bool $inWebsiteDirectory = null,
        public ?array $choices = null,
    ) {}
}
