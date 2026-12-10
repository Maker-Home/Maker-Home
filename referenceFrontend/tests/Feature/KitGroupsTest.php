<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\ApiClient\ApiTransport;
use App\Enums\KitGroup;
use Dom\Element;
use Dom\HTMLDocument;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * The component pages organized (docs/design.md ADM-20): the overview lists every group of the kit
 * (App\Enums\KitGroup) as a card, with a link to the group's page and to each of its parts there, in
 * each face; each group's page holds its parts, each under its heading with the guide's three cells and
 * the line that says where it stands, and marks itself in the row of the groups; and a group that does
 * not exist is not found.
 */
final class KitGroupsTest extends TestCase
{
    /** The faces each page is drawn in, by the end of its path: the public one, the portal's and the admin's. */
    private const array FACES = ['' => null, '/portal' => 'portal', '/admin' => 'admin'];

    public function test_the_overview_lists_every_group_with_a_link_to_its_page_and_to_each_part_in_each_face(): void
    {
        foreach (self::FACES as $path => $face) {
            $document = self::document((string) $this->get('/components'.$path)->assertOk()->getContent());

            $this->assertNotNull($document->querySelector('[data-testid="howChosen"] [data-testid="kitGroups"]'), 'The card that says how a part is chosen ends with the groups as links.');
            foreach (KitGroup::cases() as $group) {
                $page = route($group->routeName(), $group->routeParameters($face));
                $card = $document->querySelector('[data-testid="kitGroup-'.$group->value.'"]');
                $this->assertInstanceOf(Element::class, $card, $group->value.' on '.$path);
                $this->assertSame($group->title(), trim((string) $card->querySelector('.card-title')?->textContent));
                $this->assertNotNull($card->querySelector('a[href="'.$page.'"]'), 'The card leads to the group\'s page in the same face.');
                $this->assertNotNull($document->querySelector('[data-testid="howChosen"] a[href="'.$page.'"]'));
                foreach ($group->parts() as $part => [$name, $use]) {
                    $link = $card->querySelector('a[href="'.$page.'#'.$part.'"]');
                    $this->assertInstanceOf(Element::class, $link, $part.' on '.$path);
                    $this->assertSame($name, $link->textContent);
                    $this->assertStringContainsString(KitGroup::firstSentence($use), (string) $link->parentElement?->textContent);
                }
            }
        }
    }

    public function test_each_group_page_holds_its_parts_each_with_the_three_cells_of_its_guide_and_where_it_stands(): void
    {
        foreach (KitGroup::cases() as $group) {
            foreach (self::FACES as $face) {
                $address = route($group->routeName(), $group->routeParameters($face));
                $document = self::document((string) $this->get($address)->assertOk()->getContent());

                foreach ($group->parts() as $part => [$name, $use]) {
                    $section = $document->querySelector('section.mh-kit-part[aria-labelledby="'.$part.'"]');
                    $this->assertInstanceOf(Element::class, $section, $part.' on '.$address);
                    $this->assertSame($name, $section->querySelector('#'.$part)?->textContent);
                    $titles = array_map(static fn (Element $title): string => (string) $title->textContent, iterator_to_array($section->querySelectorAll('[data-testid="kitGuide"] .mh-kit-guide__title')));
                    $this->assertSame(['Use it when', 'Not for', 'How it works'], $titles, $part);
                    $this->assertSame($use, $section->querySelector('[data-testid="kitGuide"] p')?->textContent);
                    $where = $section->querySelector('[data-testid="kitWhere"]');
                    $this->assertInstanceOf(Element::class, $where, $part);
                    $this->assertStringStartsWith('Where it stands:', (string) $where->textContent);
                    $this->assertNotNull($where->querySelector('code'), 'It names the component\'s tag.');
                }
                if ($group === KitGroup::InPlace) {
                    continue 2;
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
        $this->assertNotNull($document->querySelector('[data-testid="componentLayouts"] a[href="'.route('kit.group', ['group' => 'lists', 'face' => 'portal']).'"]'), 'The layouts lead to the same group in each face.');
        $this->assertSame(route('kit.components', ['face' => 'admin']), $document->querySelector('.mh-page-header a[href$="/components/admin"]')?->getAttribute('href'), 'The way back is the overview in the same face.');
    }

    public function test_a_group_that_does_not_exist_is_not_found(): void
    {
        $this->get('/components/other')->assertNotFound();
        $this->get('/components/other/admin')->assertNotFound();
        $this->get('/components/lists/other')->assertNotFound();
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
