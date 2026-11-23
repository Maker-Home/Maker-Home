<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Portal;

use App\Enums\DocumentNodeType;
use App\Support\Portal\DocumentMarkdown;
use App\Support\Portal\DocumentNode;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\HtmlBlock;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Node\Block\Document;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Text;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MarkdownCases;

/**
 * The reader of a document's text written in Markdown (docs/design.md CNT-7, SEC-19): every case of the
 * shared file read into its tree, and what the editor gives back of it into the same tree; no link made
 * but of the three schemes and no file or picture but of the document's own, in any case of the file; and
 * a node the walk does not name drawn as its typed text, whatever made it.
 */
final class DocumentMarkdownTest extends TestCase
{
    /**
     * Each case of the shared file, by its name.
     *
     * @return array<string, array{0: string}>
     */
    public static function cases(): array
    {
        return array_map(static fn (array $case): array => [$case['name']], MarkdownCases::all());
    }

    /**
     * Each case of the shared file that the editor gives back, by its name.
     *
     * @return array<string, array{0: string}>
     */
    public static function roundTrips(): array
    {
        return array_map(static fn (array $case): array => [$case['name']], array_filter(MarkdownCases::all(), static fn (array $case): bool => $case['roundTrip'] !== null));
    }

    #[DataProvider('cases')]
    public function test_each_case_of_the_shared_file_is_read_into_its_tree(string $name): void
    {
        $case = MarkdownCases::all()[$name];

        $this->assertSame($case['tree'], MarkdownCases::tree(DocumentMarkdown::nodes($case['markdown'], MarkdownCases::files())));
    }

    #[DataProvider('roundTrips')]
    public function test_what_the_editor_gives_back_of_a_case_is_read_into_the_same_tree(string $name): void
    {
        $case = MarkdownCases::all()[$name];

        $this->assertSame($case['tree'], MarkdownCases::tree(DocumentMarkdown::nodes((string) $case['roundTrip'], MarkdownCases::files())));
    }

    #[DataProvider('cases')]
    public function test_no_case_makes_a_link_but_of_the_three_schemes_or_a_file_but_of_the_documents_own(string $name): void
    {
        $case = MarkdownCases::all()[$name];
        $nodes = DocumentMarkdown::nodes($case['markdown'], MarkdownCases::files());

        foreach (self::flat($nodes) as $node) {
            if ($node->type === DocumentNodeType::Link) {
                $this->assertMatchesRegularExpression('/^(https?|mailto):/i', (string) $node->address);
            }
            if (in_array($node->type, [DocumentNodeType::File, DocumentNodeType::Picture], true)) {
                $this->assertContains($node->fileId, MarkdownCases::files());
            }
            $this->assertTrue($node->type !== DocumentNodeType::Heading || ($node->level >= 1 && $node->level <= 3), 'A heading is of level 1 to 3.');
        }
    }

    public function test_a_node_the_walk_does_not_name_is_drawn_as_its_typed_text(): void
    {
        $document = new Document;
        $html = new HtmlBlock(HtmlBlock::TYPE_1_CODE_CONTAINER);
        $html->setLiteral('<script>alert(1)</script>');
        $document->appendChild($html);
        $fenced = new FencedCode(3, '`', 0);
        $fenced->setLiteral("<b>code</b>\n");
        $document->appendChild($fenced);
        $paragraph = new Paragraph;
        $paragraph->appendChild(new Text('Before '));
        $paragraph->appendChild(new HtmlInline('<img src=x onerror=alert(1)>'));
        $paragraph->appendChild(new Code('<i>x</i>'));
        $unsafe = new Link('javascript:alert(1)');
        $unsafe->appendChild(new HtmlInline('<em>inside</em>'));
        $paragraph->appendChild($unsafe);
        $document->appendChild($paragraph);

        $this->assertSame([
            ['type' => 'paragraph', 'children' => ['<script>alert(1)</script>']],
            ['type' => 'paragraph', 'children' => ["<b>code</b>\n"]],
            ['type' => 'paragraph', 'children' => ['Before <img src=x onerror=alert(1)><i>x</i>[<em>inside</em>](javascript:alert(1))']],
        ], MarkdownCases::tree(DocumentMarkdown::children($document, [])));
    }

    public function test_an_empty_text_has_no_node(): void
    {
        $this->assertSame([], DocumentMarkdown::nodes('', []));
        $this->assertSame([], DocumentMarkdown::nodes("\n\n  \n", []));
    }

    /**
     * Every node of a tree, each before the nodes it holds.
     *
     * @param  list<DocumentNode>  $nodes  The tree.
     * @return list<DocumentNode>
     */
    private static function flat(array $nodes): array
    {
        $all = [];
        foreach ($nodes as $node) {
            $all[] = $node;
            array_push($all, ...self::flat($node->children));
        }

        return $all;
    }
}
