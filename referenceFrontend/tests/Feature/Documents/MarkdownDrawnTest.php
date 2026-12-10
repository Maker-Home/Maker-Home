<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\ApiClient\DocumentBodyFormat;
use App\Support\Portal\VersionBody;
use Illuminate\Support\Facades\Blade;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\MarkdownCases;
use Tests\TestCase;

/**
 * A version's text drawn by the one component that draws every format (<x-feature::documents.version-body>, docs/design.md
 * CNT-7, SEC-19): every case of the shared Markdown file drawn with no element, attribute or address but
 * the reader's own; a line drawn with no space the writer did not type; a tight list and a loose one; a
 * link and a file drawn as their text where links are off; and a body of the marks and a plain one drawn
 * exactly as before.
 */
final class MarkdownDrawnTest extends TestCase
{
    /** The elements a text in Markdown may be drawn with, and the attributes each may carry. */
    private const array DRAWN = [
        'p' => [], 'h3' => ['class'], 'h4' => ['class'], 'h5' => ['class'], 'ul' => [], 'ol' => ['start'], 'li' => [],
        'blockquote' => ['class'], 'hr' => [], 'em' => [], 'strong' => [], 'br' => [],
        'a' => ['href', 'rel', 'title', 'download'], 'img' => ['class', 'src', 'alt', 'title'],
    ];

    /** Where the test draws a document's file from. */
    private const string FILES = 'https://frontend.test/files/';

    /**
     * Each case of the shared file, by its name.
     *
     * @return array<string, array{0: string}>
     */
    public static function cases(): array
    {
        return array_map(static fn (array $case): array => [$case['name']], MarkdownCases::all());
    }

    #[DataProvider('cases')]
    public function test_each_case_is_drawn_with_no_element_attribute_or_address_but_the_readers_own(string $name): void
    {
        $html = self::drawn(MarkdownCases::all()[$name]['markdown']);

        $page = new \DOMDocument;
        $page->loadHTML('<!doctype html><html><body>'.$html.'</body></html>', LIBXML_NOERROR | LIBXML_NOWARNING);
        $body = $page->getElementsByTagName('body')->item(0);
        $this->assertNotNull($body);
        foreach ($body->getElementsByTagName('*') as $element) {
            $this->assertArrayHasKey($element->tagName, self::DRAWN, 'Only the reader\'s own elements are drawn.');
            foreach ($element->attributes as $attribute) {
                $this->assertContains($attribute->name, self::DRAWN[$element->tagName], 'Only the reader\'s own attributes are drawn.');
            }
            if ($element->tagName === 'a' && ! $element->hasAttribute('download')) {
                $this->assertMatchesRegularExpression('/^(https?|mailto):/i', $element->getAttribute('href'));
            }
            if ($element->tagName === 'img' || $element->hasAttribute('download')) {
                $address = $element->getAttribute($element->tagName === 'img' ? 'src' : 'href');
                $this->assertContains(substr($address, strlen(self::FILES)), MarkdownCases::files(), 'A picture or a file is drawn only from the document\'s own.');
                $this->assertStringStartsWith(self::FILES, $address);
            }
        }
        $this->assertSame(self::text(MarkdownCases::all()[$name]['tree']), str_replace("\n", '', (string) $body->textContent), 'Every character of the text is drawn, as text.');
    }

    public function test_a_line_is_drawn_with_no_space_the_writer_did_not_type(): void
    {
        $this->assertSame(
            '<p>Some <em>emphasis</em>, <strong>strong</strong> and a <a href="https://example.org/a" rel="noopener noreferrer" title="A &quot;title&quot;">link</a>.</p>'."\n",
            self::drawn('Some *emphasis*, **strong** and a [link](https://example.org/a "A \"title\"").'),
        );
        $this->assertSame('<p>One<br>two</p>'."\n".'<h3 class="mt-3">Head</h3>'."\n".'<hr>'."\n", self::drawn("One\\\ntwo\n# Head\n\n---"));
    }

    public function test_a_tight_list_draws_its_items_without_paragraphs_and_a_loose_one_with(): void
    {
        $this->assertSame('<ul><li>One</li>'."\n".'<li>Two<ul><li>Inner</li>'."\n".'</ul>'."\n".'</li>'."\n".'</ul>'."\n", self::drawn("- One\n- Two\n  - Inner"));
        $this->assertSame('<ol start="3"><li>Three</li>'."\n".'<li>Four</li>'."\n".'</ol>'."\n", self::drawn("3. Three\n4. Four"));
        $this->assertSame('<ol ><li><p>One</p>'."\n".'</li>'."\n".'<li><p>Two</p>'."\n".'</li>'."\n".'</ol>'."\n", self::drawn("1. One\n\n2. Two"));
        $this->assertSame('<blockquote class="blockquote"><p>Quoted <em>words</em></p>'."\n".'</blockquote>'."\n", self::drawn('> Quoted *words*'));
    }

    public function test_a_picture_and_a_file_are_drawn_from_the_documents_own_address_and_with_links_off_a_link_and_a_file_are_their_text(): void
    {
        $markdown = 'See [the site](https://example.org), [the rules](file:sampleShopRules), [](file:sampleShopRules) and ![Plan](file:sampleFloorPlan)';

        $this->assertSame('<p>See <a href="https://example.org" rel="noopener noreferrer">the site</a>, <a href="'.self::FILES.'sampleShopRules" download>the rules</a>, '
            .'<a href="'.self::FILES.'sampleShopRules" download>Shop rules.pdf</a> and <img class="img-fluid rounded" src="'.self::FILES.'sampleFloorPlan" alt="Plan"></p>'."\n", self::drawn($markdown));
        $this->assertSame('<p>See the site, the rules, Shop rules.pdf and <img class="img-fluid rounded" src="'.self::FILES.'sampleFloorPlan" alt="Plan"></p>'."\n", self::drawn($markdown, false));
    }

    public function test_an_empty_text_says_so(): void
    {
        $this->assertStringContainsString('data-testid="pageEmpty">Nothing here.</p>', Blade::render('<x-feature::documents.version-body :body="$body" empty="Nothing here." />', ['body' => VersionBody::of("\n\n", VersionBody::MARKDOWN)]));
    }

    public function test_a_body_of_the_marks_and_a_plain_one_are_drawn_exactly_as_before(): void
    {
        $body = "# Head\nRead *all* of [it](https://example.org).\nnext\n- one\n- [rules](file:sampleShopRules)\n";

        $this->assertSame(
            '<h3 class="mt-3">Head</h3> <p> Read <em>all</em> of <a href="https://example.org" rel="noopener noreferrer">it</a>.<br> next </p> '
            .'<ul> <li>one</li> <li><a href="'.self::FILES.'sampleShopRules" download>rules</a></li> </ul> ',
            self::collapsed(Blade::render('<x-feature::documents.version-body :body="$body" :files="$files" :address="$address" />', ['body' => VersionBody::of($body, DocumentBodyFormat::Marks, MarkdownCases::files()), ...self::files()])),
        );
        $this->assertSame(
            '<p class="">Hold the pelican *by* its wings.</p> <p class="mb-0">&lt;b&gt;Gently&lt;/b&gt;</p> ',
            self::collapsed(Blade::render('<x-feature::documents.version-body :body="$body" />', ['body' => VersionBody::of("Hold the pelican *by* its wings.\n\n<b>Gently</b>\n", DocumentBodyFormat::Plain)])),
        );
        $this->assertNotNull(VersionBody::of("# Head\n", null)->blocks, 'A body whose format is not given, as an announcement\'s, is drawn with the marks.');
    }

    /**
     * A text written in Markdown, drawn by the component as a document's page draws it.
     *
     * @param  string  $markdown  The text.
     * @param  bool  $links  Whether a link and a file are drawn as links.
     */
    private static function drawn(string $markdown, bool $links = true): string
    {
        return Blade::render(
            '<x-feature::documents.version-body :body="$body" :files="$files" :address="$address" :links="$links" />',
            ['body' => VersionBody::of($markdown, VersionBody::MARKDOWN, MarkdownCases::files()), 'links' => $links, ...self::files()],
        );
    }

    /**
     * The document's files by id, and the closure that gives the address each is drawn from.
     *
     * @return array{files: array<string, object{name: string}>, address: \Closure(string): string}
     */
    private static function files(): array
    {
        return [
            'files' => ['sampleShopRules' => (object) ['name' => 'Shop rules.pdf'], 'sampleFloorPlan' => (object) ['name' => 'Floor plan.png']],
            'address' => static fn (string $fileId): string => self::FILES.$fileId,
        ];
    }

    /**
     * Markup with each run of white space made one space, as the marks' templates indent and break it.
     *
     * @param  string  $html  The markup.
     */
    private static function collapsed(string $html): string
    {
        return (string) preg_replace('/\s+/', ' ', $html);
    }

    /**
     * The text a tree draws, a line break and a rule drawing none and a file with no text its name, as the
     * page's text reads it with the line ends between blocks taken away.
     *
     * @param  list<mixed>  $tree  The tree, in the file's shape.
     */
    private static function text(array $tree): string
    {
        $text = '';
        foreach ($tree as $node) {
            if (is_string($node)) {
                $text .= $node;
            } elseif (is_array($node) && is_array($node['children'] ?? null)) {
                $text .= self::text(array_values($node['children']));
            } elseif (is_array($node) && ($node['type'] ?? null) === 'file') {
                $text .= self::files()['files'][(string) $node['fileId']]->name;
            }
        }

        return $text;
    }
}
