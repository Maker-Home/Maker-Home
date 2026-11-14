<?php

declare(strict_types=1);

namespace App\Support\Admin;

/**
 * One part of the admin menu as a person is shown it ({@see AdminMenu::sectionsFor()}): a group under its
 * heading, drawn as a <details> element that is open or closed, or entries that stand with no heading,
 * such as the home page, a group left with one entry, or the whole of a short menu.
 */
final readonly class AdminMenuSection
{
    /**
     * @param  ?AdminMenuGroup  $group  The group drawn under its heading; null for entries with no heading.
     * @param  list<AdminMenuEntry>  $entries  Its entries, in the order the menu shows them.
     * @param  bool  $open  Whether the group is drawn open: it holds the page shown, or it opens by default.
     */
    public function __construct(
        public ?AdminMenuGroup $group,
        public array $entries,
        public bool $open = false,
    ) {}
}
