<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use Tests\TestCase;

/**
 * The permissions component's script runs wherever the component is drawn: each page that draws it, and
 * each page that opens in a modal a form that draws it, names public/assets/permissions.js in its scripts,
 * since a page drawn in a modal or a part redrawn in place brings no script of its own and the script
 * starts every component the modal or the part brings.
 */
final class PermissionsScriptLoadedTest extends TestCase
{
    /** The pages that draw the component, or open a modal whose form draws it, by template. */
    private const array PAGES = [
        'admin/roles/index' => 'opens New role in a modal',
        'admin/roles/new' => 'draws the form of a new role',
        'admin/roles/show' => 'draws the form of a role',
        'admin/roles/permissions' => 'draws the list of permissions',
        'admin/roles/person' => 'draws what a person holds, redrawn in place',
        'admin/certifications/show' => 'draws the card of what it gives, redrawn in place, and opens Edit permissions in a modal',
        'admin/certifications/permissions' => 'draws the form of a certification\'s permissions',
        'admin/keys/index' => 'opens New API key in a modal',
        'admin/keys/new' => 'draws the form of a new key',
        'admin/keys/show' => 'draws what a key is given',
    ];

    public function test_each_page_that_draws_the_component_or_opens_it_in_a_modal_loads_its_script(): void
    {
        $missing = [];
        foreach (array_keys(self::PAGES) as $page) {
            $text = (string) file_get_contents(resource_path('views/'.$page.'.blade.php'));
            if (preg_match('/<x-slot:scripts>.*?\/assets\/permissions\.js.*?<\/x-slot:scripts>/s', $text) !== 1) {
                $missing[] = $page;
            }
        }

        $this->assertSame([], $missing, 'Each of these pages draws the permissions component, or opens it in a modal, without its script.');
    }

    public function test_every_template_that_draws_the_component_is_one_of_those_pages_or_a_part_of_one(): void
    {
        $root = resource_path('views/');
        $parts = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'admin', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && preg_match('/<x-permissions\b/', (string) file_get_contents($file->getPathname())) === 1) {
                $parts[] = substr($file->getPathname(), strlen($root), -strlen('.blade.php'));
            }
        }
        $pages = array_keys(self::PAGES);
        $unloaded = [];
        foreach ($parts as $part) {
            $includedBy = array_filter($pages, static fn (string $page): bool => str_contains((string) file_get_contents($root.$page.'.blade.php'), "'".str_replace('/', '.', $part)."'"));
            if (! in_array($part, $pages, true) && $includedBy === []) {
                $unloaded[] = $part;
            }
        }

        $this->assertNotSame([], $parts);
        $this->assertSame([], $unloaded, 'Each of these templates draws the permissions component on a page that does not load its script.');
    }
}
