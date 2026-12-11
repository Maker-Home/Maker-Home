<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\ApiClient\ApiTransport;
use App\Enums\KitGroup;
use App\Enums\ThemeGroup;
use App\Support\Kit\KitComponents;
use App\Support\Kit\ReferenceMenu;
use Dom\Element;
use Dom\HTMLDocument;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * Frontend components as a reference (docs/design.md ADM-20): the overview and every group's page are drawn
 * in the reference's own layout, with the menu's four sections and the page shown marked; the overview's
 * two indexes link to every group of the kit (App\Enums\KitGroup) and of the theme (App\Enums\ThemeGroup)
 * and to each entry there; each group's page holds an entry for each of its components with its heading,
 * its line and its usage; every component under resources/views/components is named by exactly one entry;
 * each theme page holds its elements; and a group that does not exist, or a page in a face's layout, is not
 * found.
 */
final class KitGroupsTest extends TestCase
{
    public function test_the_overview_and_every_group_page_draw_the_reference_layout_with_the_page_shown_marked(): void
    {
        $menu = new ReferenceMenu;
        $pages = ['/components' => null];
        foreach ([...$menu->kit()->entries, ...$menu->theme()->entries] as $entry) {
            if ($entry->layout === null) {
                $pages[route($entry->routeName, $entry->parameters, false)] = $entry;
            }
        }
        $this->assertCount(1 + count(KitGroup::withPages()) + count(ThemeGroup::cases()), $pages, 'Every group but Acting in place is drawn in the reference\'s layout.');

        foreach ($pages as $path => $shown) {
            $html = (string) $this->get($path)->assertOk()->getContent();
            $document = self::document($html);

            $this->assertStringContainsString('<html lang="en" data-bs-theme="light"', $html, 'The reference is light for nobody signed in.');
            $this->assertSame('Frontend components', $document->querySelector('header [data-testid="referenceTitle"]')?->textContent, $path);
            $this->assertNull($document->querySelector('header .mh-search'), 'The reference\'s header holds no search.');
            $this->assertNull($document->querySelector('[data-testid="accountMenu"]'), 'Nobody is signed in.');
            $navigation = $document->querySelector('nav.mh-menu--side[data-testid="referenceNavigation"]');
            $this->assertInstanceOf(Element::class, $navigation, $path);
            $sections = [];
            foreach ($navigation->querySelectorAll('details.mh-menu__group > summary .mh-menu__heading') as $heading) {
                $sections[] = $heading->textContent;
            }
            $this->assertSame(['Kit', 'Theme', 'Sample pages', 'The faces'], $sections, $path);
            $current = $navigation->querySelectorAll('a[aria-current="page"]');
            if ($shown === null) {
                $this->assertCount(0, $current, 'The overview is no entry of the menu.');
                $this->assertTrue($navigation->querySelector('[data-testid="menuGroup-kit"]')?->hasAttribute('open'), 'Kit is open on the overview.');

                continue;
            }
            $this->assertCount(1, $current, $path);
            $marked = $current->item(0);
            $this->assertInstanceOf(Element::class, $marked);
            $this->assertSame(route($shown->routeName, $shown->parameters), $marked->getAttribute('href'));
            $this->assertSame($shown->label, $marked->textContent);
            $this->assertTrue($marked->closest('details')?->hasAttribute('open'), 'The section of the page shown is open.');
            $this->assertCount(1, $navigation->querySelectorAll('details[open]'), 'One section is open.');
            $this->assertSame(route('kit.components'), $document->querySelector('.mh-page-header a[href="'.route('kit.components').'"]')?->getAttribute('href'), 'The way back is the overview.');
        }
    }

    public function test_an_entry_of_a_page_in_another_layout_names_that_layout(): void
    {
        $document = self::document((string) $this->get('/components')->assertOk()->getContent());

        $samples = $document->querySelector('[data-testid="referenceNavigation"] [data-testid="menuGroup-samples"]');
        $this->assertInstanceOf(Element::class, $samples);
        $this->assertSame('member layout', $samples->querySelector('a[href="'.route('kit.roster').'"] .mh-menu__detail')?->textContent);
        $this->assertSame('admin layout', $samples->querySelector('a[href="'.route('kit.record').'"] .mh-menu__detail')?->textContent);
        $this->assertSame('public layout', $samples->querySelector('a[href="'.route('kit.register').'"] .mh-menu__detail')?->textContent);
        $faces = $document->querySelector('[data-testid="menuGroup-faces"]');
        $this->assertInstanceOf(Element::class, $faces);
        $this->assertSame('admin layout', $faces->querySelector('a[href="'.route('kit.shell', ['area' => 'admin']).'"] .mh-menu__detail')?->textContent);
        $this->assertSame('badge layout', $faces->querySelector('a[href="'.route('kit.sketch', ['sketch' => 'badge']).'"] .mh-menu__detail')?->textContent);
        $this->assertSame('member layout', $document->querySelector('[data-testid="menuGroup-kit"] a[href="'.route('kit.inPlace').'"] .mh-menu__detail')?->textContent);
        $this->assertNull($document->querySelector('[data-testid="menuGroup-kit"] a[href="'.route('kit.group', ['group' => 'lists']).'"] .mh-menu__detail'), 'A group in the reference\'s layout names none.');
    }

    public function test_the_overview_indexes_every_kit_group_and_theme_group_with_a_link_to_each_entry(): void
    {
        $document = self::document((string) $this->get('/components')->assertOk()->getContent());

        foreach (KitGroup::cases() as $group) {
            $page = route($group->routeName(), $group->routeParameters());
            $index = $document->querySelector('[data-testid="kitIndex"] [data-testid="kitGroup-'.$group->value.'"]');
            $this->assertInstanceOf(Element::class, $index, $group->value);
            $this->assertSame($group->title(), $index->querySelector('a[href="'.$page.'"]')?->textContent, 'The group\'s title leads to its page.');
            foreach ($group->entries() as $tag => [$name, $line]) {
                $link = $index->querySelector('a[href="'.$page.'#'.KitGroup::anchor($tag).'"]');
                $this->assertInstanceOf(Element::class, $link, $tag);
                $this->assertSame('<x-'.$tag.'>', $link->textContent);
                $this->assertStringContainsString($line, (string) $link->parentElement?->textContent);
            }
        }
        foreach (ThemeGroup::cases() as $group) {
            $page = route($group->routeName(), $group->routeParameters());
            $index = $document->querySelector('[data-testid="themeIndex"] [data-testid="themeGroup-'.$group->value.'"]');
            $this->assertInstanceOf(Element::class, $index, $group->value);
            $this->assertSame($group->title(), $index->querySelector('a[href="'.$page.'"]')?->textContent);
            foreach ($group->elements() as $element => $shown) {
                $this->assertSame($shown['name'], $index->querySelector('a[href="'.$page.'#'.$element.'"]')?->textContent, $element);
            }
        }
    }

    public function test_each_group_page_holds_an_entry_for_each_of_its_components_with_its_heading_line_and_usage(): void
    {
        foreach (KitGroup::cases() as $group) {
            $address = route($group->routeName(), $group->routeParameters());
            $document = self::document((string) $this->get($address)->assertOk()->getContent());

            foreach ($group->entries() as $tag => [$name, $line]) {
                $anchor = KitGroup::anchor($tag);
                $section = $document->querySelector('section.mh-kit-part[aria-labelledby="'.$anchor.'"]');
                $this->assertInstanceOf(Element::class, $section, $tag.' on '.$address);
                $this->assertSame('<x-'.$tag.'> '.$name, $section->querySelector('#'.$anchor)?->textContent);
                $this->assertStringContainsString($line, (string) $section->querySelector('[data-testid="kitLine"]')?->textContent);
                if (! str_starts_with($tag, 'kit.')) {
                    $this->assertNotNull($section->querySelector('[data-testid="kitUsage"] code'), $tag.' says its usage.');
                }
            }
        }
    }

    public function test_every_component_is_named_by_exactly_one_entry(): void
    {
        $folder = resource_path('views/components');
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS));
        $entries = [];
        foreach (KitGroup::cases() as $group) {
            foreach (array_keys($group->entries()) as $tag) {
                $entries[] = $tag;
            }
        }
        $this->assertSame(array_values(array_unique($entries)), $entries, 'No component has two entries.');

        $named = [];
        foreach ($files as $file) {
            $tag = str_replace('/', '.', substr((string) $file, strlen($folder) + 1, -strlen('.blade.php')));
            $entry = KitComponents::entryOf($tag);
            $this->assertContains($entry, $entries, $tag.' has an entry, its own or its parent\'s.');
            if ($entry !== $tag) {
                $this->assertContains($tag, KitComponents::children($entry), $tag.' is drawn under '.$entry.'.');
            }
            $named[] = $entry;
        }
        $this->assertSame([], array_values(array_diff($entries, $named)), 'Every entry names a component that is there.');
    }

    public function test_a_theme_page_holds_its_elements_each_in_the_themes_own_markup(): void
    {
        foreach (ThemeGroup::cases() as $group) {
            $address = route($group->routeName(), $group->routeParameters());
            $document = self::document((string) $this->get($address)->assertOk()->getContent());

            foreach ($group->elements() as $element => $shown) {
                $section = $document->querySelector('section.mh-kit-part[aria-labelledby="'.$element.'"]');
                $this->assertInstanceOf(Element::class, $section, $element.' on '.$address);
                $this->assertSame($shown['name'], $section->querySelector('#'.$element)?->textContent);
                $this->assertNotNull($section->querySelector('.mh-kit-theme > *'), $element.' is drawn.');
                if ($shown['kit'] !== null) {
                    $entry = KitGroup::entry($shown['kit']);
                    $this->assertSame(route($entry['group']->routeName(), $entry['group']->routeParameters()).'#'.KitGroup::anchor($shown['kit']), $section->querySelector('[data-testid="kitLine"] a')?->getAttribute('href'), $element.' leads to the kit\'s entry.');
                }
            }
        }
    }

    public function test_a_group_that_does_not_exist_is_not_found(): void
    {
        $this->get('/components/other')->assertNotFound();
        $this->get('/components/theme/other')->assertNotFound();
    }

    public function test_a_page_in_a_faces_layout_is_not_found(): void
    {
        $this->get('/components/admin')->assertNotFound();
        $this->get('/components/portal')->assertNotFound();
        $this->get('/components/lists/admin')->assertNotFound();
        $this->get('/components/theme/forms/portal')->assertNotFound();
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(ApiTransport::class, (new ScriptedApi)->always('GET', '/api/v1/organization', 200, A::organization()));
    }

    /**
     * A page's markup as a document to query.
     *
     * @param  string  $html  The page.
     */
    private static function document(string $html): HTMLDocument
    {
        return HTMLDocument::createFromString($html, LIBXML_NOERROR);
    }
}
