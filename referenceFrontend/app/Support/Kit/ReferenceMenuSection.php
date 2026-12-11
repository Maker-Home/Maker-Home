<?php

declare(strict_types=1);

namespace App\Support\Kit;

/**
 * One section of the menu of Frontend components ({@see ReferenceMenu}): its heading and its entries, in the
 * order the menu shows them. The layout draws it as a group of the menu (<x-menu.group>).
 */
final readonly class ReferenceMenuSection
{
    /**
     * @param  string  $key  The section's key, which its test id carries.
     * @param  string  $label  Its heading.
     * @param  list<ReferenceMenuEntry>  $entries  Its entries.
     */
    public function __construct(
        public string $key,
        public string $label,
        public array $entries,
    ) {}

    /**
     * Whether one of its entries opens the page shown ({@see ReferenceMenuEntry::opens()}).
     *
     * @param  ?string  $routeName  The route of the page shown; null where none matched.
     * @param  array<string, mixed>  $parameters  The parameters of the page shown.
     */
    public function hasPageShown(?string $routeName, array $parameters): bool
    {
        foreach ($this->entries as $entry) {
            if ($entry->opens($routeName, $parameters)) {
                return true;
            }
        }

        return false;
    }
}
