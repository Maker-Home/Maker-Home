<?php

declare(strict_types=1);

namespace App\Support\Kit;

use App\Enums\KitGroup;
use App\Enums\ThemeGroup;

/**
 * One entry of the menu of Frontend components ({@see ReferenceMenu}): what it says, the route it opens with
 * that route's parameters, the two words that name the layout of a page drawn in an app's layout or a
 * shell of its own, and the group of the kit or the theme whose page it opens.
 */
final readonly class ReferenceMenuEntry
{
    /**
     * @param  string  $label  What the menu says.
     * @param  string  $routeName  The named route it opens.
     * @param  array<string, string>  $parameters  The route's parameters.
     * @param  ?string  $layout  The layout the page is drawn in, in two words ("member layout"); null for a page in the reference's own.
     * @param  KitGroup|ThemeGroup|null  $group  The group whose page it opens; null for a sample page or a shell.
     */
    public function __construct(
        public string $label,
        public string $routeName,
        public array $parameters = [],
        public ?string $layout = null,
        public KitGroup|ThemeGroup|null $group = null,
    ) {}

    /**
     * Whether the entry opens the page shown: its route, with each of its parameters as the request has it.
     *
     * @param  ?string  $routeName  The route of the page shown; null where none matched.
     * @param  array<string, mixed>  $parameters  The parameters of the page shown.
     */
    public function opens(?string $routeName, array $parameters): bool
    {
        if ($routeName !== $this->routeName) {
            return false;
        }
        foreach ($this->parameters as $name => $value) {
            if (($parameters[$name] ?? null) !== $value) {
                return false;
            }
        }

        return true;
    }
}
