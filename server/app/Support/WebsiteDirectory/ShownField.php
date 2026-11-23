<?php

declare(strict_types=1);

namespace App\Support\WebsiteDirectory;

/**
 * One value a website directory entry shows (docs/design.md DIR-1): the field's key and name, and the value its
 * person chose to show.
 */
final readonly class ShownField
{
    /**
     * @param  string  $key  The field's key.
     * @param  string  $name  The field's name.
     * @param  string  $value  The person's value.
     */
    public function __construct(
        public string $key,
        public string $name,
        public string $value,
    ) {}
}
