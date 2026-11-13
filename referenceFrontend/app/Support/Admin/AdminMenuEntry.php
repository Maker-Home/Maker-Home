<?php

declare(strict_types=1);

namespace App\Support\Admin;

/**
 * One entry of the admin screens' menu: what it says, the route it opens and where it stands.
 */
final readonly class AdminMenuEntry
{
    /**
     * @param  string  $label  What the menu says, in the project's words.
     * @param  string  $routeName  The named route it opens, which takes no parameters.
     * @param  int  $position  Where it stands: lower first, and entries at one position by label.
     */
    public function __construct(
        public string $label,
        public string $routeName,
        public int $position,
    ) {}
}
