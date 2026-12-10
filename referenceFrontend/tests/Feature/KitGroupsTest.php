<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\ApiClient\ApiTransport;
use App\Enums\KitGroup;
use App\Enums\ThemeGroup;
use App\Support\Kit\KitComponents;
use Dom\Element;
use Dom\HTMLDocument;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * The component pages as a reference (docs/design.md ADM-20): the overview's two indexes link to every
 * group of the kit (App\Enums\KitGroup) and of the theme (App\Enums\ThemeGroup) and to each entry there,
 * in each face; each group's page holds an entry for each of its components with its heading, its line and
 * its usage; every component under resources/views/components is named by exactly one entry; each theme
 * page holds its elements; and a group that does not exist is not found.
 */
final class KitGroupsTest extends TestCase
{
    /** The faces each page is drawn in, by the end of its path: the public one, the portal's and the admin's. */
    private const array FACES = ['' => null, '/portal' => 'portal', '/admin' => 'admin'];

    public function test_the_overview_indexes_every_kit_group_and_theme_group_with_a_link_to_each_entry_in_each_face(): void
    {
        foreach (self::FACES as $path => $face) {
            $document = self::document((string) $this->get('/components'.$path)->assertOk()->getContent());

            foreach (KitGroup::cases() as $group) {
                $page = route($group->routeName(), $group->routeParameters($face));
                $index = $document->querySelector('[data-testid="kitIndex"] [data-testid="kitGroup-'.$group->value.'"]');
                $this->assertInstanceOf(Element::class, $index, $group->value.' on '.$path);
                $this->assertSame($group->title(), $index->querySelector('a[href="'.$page.'"]')?->textContent, 'The group\'s title leads to its page in the same face.');
                foreach ($group->entries() as $tag => [$name, $line]) {
                    $link = $index->querySelector('a[href="'.$page.'#'.KitGroup::anchor($tag).'"]');
                    $this->assertInstanceOf(Element::class, $link, $tag.' on '.$path);
                    $this->assertSame('<x-'.$tag.'>', $link->textContent);
                    $this->assertStringContainsString($line, (string) $link->parentElement?->textContent);
                }
            }
            foreach (ThemeGroup::cases() as $group) {
                $page = route($group->routeName(), $group->routeParameters($face));
                $index = $document->querySelector('[data-testid="themeIndex"] [data-testid="themeGroup-'.$group->value.'"]');
                $this->assertInstanceOf(Element::class, $index, $group->value.' on '.$path);
                $this->assertSame($group->title(), $index->querySelector('a[href="'.$page.'"]')?->textContent);
                foreach ($group->elements() as $element => $shown) {
                    $this->assertSame($shown['name'], $index->querySelector('a[href="'.$page.'#'.$element.'"]')?->textContent, $element.' on '.$path);
                }
            }
        }
    }

    public function test_each_group_page_holds_an_entry_for_each_of_its_components_with_its_heading_line_and_usage(): void
    {
        foreach (KitGroup::cases() as $group) {
            $address = route($group->routeName(), $group->routeParameters(null));
            $document = self::document((string) $this->get($address)->assertOk()->getContent());

            foreach ($group->entries() as $tag => [$name, $line]) {
                $anchor = KitGroup::anchor($tag);
                $section = $document->querySelector('section.mh-kit-part[aria-labelledby="'.$anchor.'"]');
                $this->assertInstanceOf(Element::class, $section, $tag.' on '.$address);
                $this->assertSame('<x-'.$tag.'> '.$name, $section->querySelector('#'.$anchor)?->textContent);
                $this->assertStringContainsString($line, (string) $section->querySelector('[data-testid="kitLine"]')?->textContent);
                if (! str_starts_with($tag, 'kit.') && ! in_array($tag, ['source-footer', 'theme-choice', 'dev-bar', 'dev-bar-choice', 'badge-dialog', 'badge-notices'], true)) {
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
            foreach (self::FACES as $face) {
                $address = route($group->routeName(), $group->routeParameters($face));
                $document = self::document((string) $this->get($address)->assertOk()->getContent());

                foreach ($group->elements() as $element => $shown) {
                    $section = $document->querySelector('section.mh-kit-part[aria-labelledby="'.$element.'"]');
                    $this->assertInstanceOf(Element::class, $section, $element.' on '.$address);
                    $this->assertSame($shown['name'], $section->querySelector('#'.$element)?->textContent);
                    $this->assertNotNull($section->querySelector('.mh-kit-theme > *'), $element.' is drawn.');
                    if ($shown['kit'] !== null) {
                        $entry = KitGroup::entry($shown['kit']);
                        $this->assertStringEndsWith('#'.KitGroup::anchor($shown['kit']), (string) $section->querySelector('[data-testid="kitLine"] a')?->getAttribute('href'), $element.' leads to the kit\'s entry.');
                        $this->assertSame($entry['group'], KitGroup::entry($shown['kit'])['group']);
                    }
                }
            }
        }
    }

    public function test_a_group_page_marks_itself_in_the_row_of_groups_and_leads_to_the_others_in_its_face(): void
    {
        $document = self::document((string) $this->get('/components/lists/admin')->assertOk()->getContent());

        $row = $document->querySelector('main [data-testid="kitGroups"]');
        $this->assertInstanceOf(Element::class, $row);
        $current = $row->querySelectorAll('a[aria-current="page"]');
        $this->assertCount(1, $current);
        $shown = $current->item(0);
        $this->assertInstanceOf(Element::class, $shown);
        $this->assertSame(route('kit.group', ['group' => 'lists', 'face' => 'admin']), $shown->getAttribute('href'));
        $this->assertSame('Lists', $shown->textContent);
        $this->assertNotNull($row->querySelector('a[href="'.route('kit.group', ['group' => 'forms', 'face' => 'admin']).'"]'));
        $this->assertNotNull($row->querySelector('a[href="'.route('kit.inPlace').'"]'), 'Acting in place leads to the page of the parts that act in place.');
        $this->assertNotNull($document->querySelector('main [data-testid="themeGroups"] a[href="'.route('kit.theme', ['group' => 'forms', 'face' => 'admin']).'"]'), 'The theme\'s groups stand in a row of their own.');
        $this->assertNotNull($document->querySelector('[data-testid="componentLayouts"] a[href="'.route('kit.group', ['group' => 'lists', 'face' => 'portal']).'"]'), 'The layouts lead to the same group in each face.');
        $this->assertSame(route('kit.components', ['face' => 'admin']), $document->querySelector('.mh-page-header a[href$="/components/admin"]')?->getAttribute('href'), 'The way back is the overview in the same face.');
    }

    public function test_a_group_that_does_not_exist_is_not_found(): void
    {
        $this->get('/components/other')->assertNotFound();
        $this->get('/components/other/admin')->assertNotFound();
        $this->get('/components/lists/other')->assertNotFound();
        $this->get('/components/theme/other')->assertNotFound();
        $this->get('/components/theme/forms/other')->assertNotFound();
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
